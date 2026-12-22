import { createHash } from 'node:crypto';
import { type CreateTableBuilder, type Kysely, sql } from 'kysely';
import type { SahmatiDatabase } from './schema.js';
import { ulid } from '../support.js';
import { isDuplicate } from '../context.js';

type Builder = CreateTableBuilder<string, never>;
const TS = 'varchar(30)';

function base(t: Builder): Builder {
  return t
    .addColumn('id', 'varchar(26)', (c) => c.primaryKey())
    .addColumn('created_at', TS, (c) => c.notNull())
    .addColumn('updated_at', TS, (c) => c.notNull());
}
function principal(t: Builder): Builder {
  return t.addColumn('principal_type', 'varchar(191)', (c) => c.notNull()).addColumn('principal_id', 'varchar(191)', (c) => c.notNull());
}

/** The schema this version of Sahmati expects: the number of the last step below. */
export const SCHEMA_VERSION = 9;

interface Step {
  version: number;
  run: (m: Migration) => Promise<void>;
}

interface Migration {
  db: Kysely<any>;
  prefix: string;
  mysql: boolean;
  index: (name: string, tableName: string, cols: string[], unique?: boolean) => Promise<void>;
}

/**
 * Numbered schema steps. Each is idempotent: an install from before `schema_version` existed
 * (0.1.0, or one upgraded by later ad hoc steps) starts at 0 and runs them all, and a step
 * interrupted part-way can run again. Never edit a released step; add a new one.
 */
const STEPS: Step[] = [
  { version: 1, run: createTables },
  // 0.1.0 tables lack these columns.
  { version: 2, run: async ({ db }) => {
    await addMissing(db, 'principal_states', [['inactivity_erased_at', TS], ['erasure_generation', 'integer']]);
    await addMissing(db, 'erasures', [['generation', 'integer']]);
    await addMissing(db, 'holds', [['resource', 'text'], ['resource_hash', 'varchar(64)']]);
    await addMissing(db, 'data_requests', [['progress', 'text']]);   // widened on MySQL by step 5
  } },
  // 0.1.0 kept one Rule 8(3) hold per person with a JSON scope: one row per resource now.
  { version: 3, run: async (m) => {
    await splitHolds(m.db);
    await m.index('holds_resource', 'holds', ['principal_type', 'principal_id', 'resource_hash'], true);
  } },
  // Erase-once is per erasure (H-6): 0.1.0 had a unique key without the generation.
  { version: 4, run: async (m) => {
    await dropIndex(m.db, m.mysql, m.prefix, 'erasures_once', 'erasures');
    await m.index('erasures_generation', 'erasures', ['principal_type', 'principal_id', 'generation', 'resource_hash'], true);
    await m.index('erasures_request', 'erasures', ['request_id']);
  } },
  // MySQL `text` stops at 64 KB; access exports and erasure progress can be larger.
  { version: 5, run: async (m) => {
    if (m.mysql) await widenToLongtext(m.db, m.prefix, 'data_requests', ['response', 'progress']);
  } },
  // The processor notification outbox (PN-1 … PN-4), same table name and columns as Laravel's.
  { version: 6, run: async ({ db, mysql, index }) => {
    await principal(base(db.schema.createTable('processor_notifications').ifNotExists() as unknown as Builder))
      .addColumn('processor', 'varchar(191)', (c) => c.notNull())
      .addColumn('event', 'varchar(64)', (c) => c.notNull())
      .addColumn('payload', mysql ? sql`longtext` : 'text', (c) => c.notNull())
      .addColumn('channel', 'varchar(16)', (c) => c.notNull())
      .addColumn('status', 'varchar(16)', (c) => c.notNull())
      .addColumn('attempts', 'integer', (c) => c.notNull().defaultTo(0))
      .addColumn('last_error', 'text')
      .addColumn('delivered_at', TS)
      .addColumn('next_attempt_at', TS)
      .addColumn('claimed_until', TS)
      .execute();
    await index('processor_notifications_due', 'processor_notifications', ['status', 'next_attempt_at']);
    await index('processor_notifications_ref', 'processor_notifications', ['principal_type', 'principal_id']);
  } },
  // Two publishes at once could both take the same notice version (review 2.7).
  { version: 7, run: async ({ db, index }) => {
    await addNullable(db, 'notices', [['scope_hash', 'varchar(64)']]);
    await backfillScopeHash(db);
    await renumberDuplicateVersions(db);   // older releases could already hold two with one version
    await index('notices_scope_version', 'notices', ['scope_hash', 'version'], true);
  } },
  // Consent records ordered by a per-person sequence, not the app server's clock (review 2.10), and
  // a unique key so two concurrent withdrawals can't both be saved (2.14). Older rows keep null,
  // which sorts before every new row; nulls never conflict in a unique index.
  { version: 8, run: async ({ db, index }) => {
    await addNullable(db, 'consents', [['seq', 'integer']]);
    await index('consents_seq', 'consents', ['principal_type', 'principal_id', 'purpose_key', 'seq'], true);
  } },
  // Who handled a request (review 2.22).
  { version: 9, run: async ({ db }) => {
    await addNullable(db, 'data_requests', [['handled_by', 'varchar(191)']]);
  } },
];

/**
 * Gives notices that share a scope and version the next free versions, in publish order, so the
 * unique (scope_hash, version) index can be created. Ids don't change, so consents still point
 * to the notice they were given against.
 */
async function renumberDuplicateVersions(db: Kysely<any>): Promise<void> {
  const rows = await db.selectFrom('notices').select(['id', 'scope_hash', 'version', 'published_at'])
    .orderBy('scope_hash').orderBy('version').orderBy('published_at').orderBy('id').execute();
  const byScope = new Map<string, Array<{ id: string; version: number }>>();
  for (const r of rows) {
    const list = byScope.get(r.scope_hash) ?? [];
    list.push({ id: r.id, version: Number(r.version) });
    byScope.set(r.scope_hash, list);
  }
  for (const list of byScope.values()) {
    const seen = new Set<number>();
    let next = Math.max(...list.map((n) => n.version));
    for (const n of list) {
      if (!seen.has(n.version)) { seen.add(n.version); continue; }
      next += 1;
      seen.add(next);
      await db.updateTable('notices').set({ version: next }).where('id', '=', n.id).execute();
    }
  }
}

/**
 * Brings Sahmati's tables to SCHEMA_VERSION, running only the steps not yet recorded in
 * `schema_version`. Safe to run on every deploy and from several processes at once.
 * Prefer running it from your own migration tool: `await sahmati.migrate()`.
 */
export async function migrate(db: Kysely<SahmatiDatabase>, prefix: string): Promise<void> {
  const any = db as unknown as Kysely<any>;
  // MySQL has no CREATE INDEX IF NOT EXISTS: create it and ignore "duplicate key name" there.
  const mysql = /mysql/i.test(db.getExecutor().adapter.constructor.name);
  const index = (on: Kysely<any>) => async (name: string, tableName: string, cols: string[], unique = false) => {
    let b = on.schema.createIndex(`${prefix}${name}`).on(tableName).columns(cols);
    if (!mysql) b = b.ifNotExists();
    if (unique) b = b.unique();
    try {
      await b.execute();
    } catch (error) {
      if (!(mysql && (error as { errno?: number }).errno === 1061)) throw error;   // ER_DUP_KEYNAME
    }
  };

  // One process at a time on Postgres and MySQL (a session lock on one pooled connection);
  // SQLite has a single writer. Steps are idempotent either way.
  const postgres = /postgres/i.test(db.getExecutor().adapter.constructor.name);
  await any.connection().execute(async (conn) => {
    const lock = `${prefix}migrate`;
    if (postgres) await sql`select pg_advisory_lock(hashtext(${lock}))`.execute(conn);
    if (mysql) {
      // 1 = locked; 0 = timed out, NULL = error. Never run the steps unlocked.
      const { rows } = await sql<{ got: number | null }>`select get_lock(${lock}, 300) as got`.execute(conn);
      if (Number(rows[0]?.got) !== 1) throw new Error(`Sahmati migrate(): could not take the MySQL lock "${lock}" within 300 seconds; another migrate() may still be running.`);
    }
    try {
      const current = await schemaVersion(conn);
      for (const step of STEPS) {
        if (step.version <= current) continue;
        await step.run({ db: conn, prefix, mysql, index: index(conn) });
        // Never moves backwards if another process got further first.
        await conn.updateTable('schema_version').set({ version: step.version, updated_at: new Date().toISOString() })
          .where('id', '=', 'sahmati').where('version', '<', step.version).execute();
      }
    } finally {
      if (postgres) await sql`select pg_advisory_unlock(hashtext(${lock}))`.execute(conn);
      if (mysql) await sql`select release_lock(${lock})`.execute(conn);
    }
  });
}

/** The recorded schema version, creating the record (at 0) if there is none. */
async function schemaVersion(db: Kysely<any>): Promise<number> {
  await db.schema.createTable('schema_version').ifNotExists()
    .addColumn('id', 'varchar(32)', (c) => c.primaryKey())
    .addColumn('version', 'integer', (c) => c.notNull())
    .addColumn('updated_at', TS, (c) => c.notNull())
    .execute();
  const read = async () => (await db.selectFrom('schema_version').select('version').where('id', '=', 'sahmati').executeTakeFirst())?.version;
  const found = await read();
  if (found !== undefined) return Number(found);
  try {
    await db.insertInto('schema_version').values({ id: 'sahmati', version: 0, updated_at: new Date().toISOString() }).execute();
  } catch (error) {
    if (!isDuplicate(error)) throw error;   // another process created it
  }
  return Number((await read()) ?? 0);
}

/** Version 1: every table and plain index, in its current shape, if missing. */
async function createTables({ db: any, mysql, index }: Migration): Promise<void> {
  const table = (name: string) => any.schema.createTable(name).ifNotExists() as unknown as Builder;
  const text = 'text';
  const large = mysql ? sql`longtext` : 'text';
  await base(table('purposes'))
    .addColumn('key', 'varchar(191)', (c) => c.notNull().unique())
    .addColumn('name', 'varchar(255)', (c) => c.notNull())
    .addColumn('basis', 'varchar(32)', (c) => c.notNull())
    .addColumn('legitimate_use', 'varchar(64)')
    .addColumn('data_items', text, (c) => c.notNull())
    .addColumn('description', text)
    .addColumn('retention_days', 'integer')
    .addColumn('child_blocked', 'integer', (c) => c.notNull().defaultTo(0))
    .addColumn('child_exemption', 'varchar(255)')
    .addColumn('active', 'integer', (c) => c.notNull().defaultTo(1))
    .execute();

  await base(table('notices'))
    .addColumn('purpose_keys', text, (c) => c.notNull())
    .addColumn('version', 'integer', (c) => c.notNull())
    .addColumn('locale', 'varchar(16)', (c) => c.notNull())
    .addColumn('body', text, (c) => c.notNull())
    .addColumn('data_items', text, (c) => c.notNull())
    .addColumn('withdraw_url', 'varchar(1024)', (c) => c.notNull())
    .addColumn('rights_url', 'varchar(1024)', (c) => c.notNull())
    .addColumn('complaint_info', text, (c) => c.notNull())
    .addColumn('contact', text, (c) => c.notNull())
    .addColumn('published_at', TS)
    .execute();
  await index('notices_locale', 'notices', ['locale', 'published_at']);

  await principal(base(table('consents')))
    .addColumn('purpose_key', 'varchar(191)', (c) => c.notNull())
    .addColumn('notice_id', 'varchar(26)')
    .addColumn('action', 'varchar(16)', (c) => c.notNull())
    .addColumn('actor', 'varchar(16)', (c) => c.notNull())
    .addColumn('actor_ref', 'varchar(191)')
    .addColumn('source', 'varchar(32)')
    .addColumn('ip', 'varchar(64)')
    .addColumn('user_agent', 'varchar(255)')
    .addColumn('at', TS, (c) => c.notNull())
    .execute();
  await index('consents_lookup', 'consents', ['principal_type', 'principal_id', 'purpose_key', 'id']);
  await index('consents_latest', 'consents', ['principal_type', 'principal_id', 'purpose_key', 'at']);

  await principal(base(table('principal_states')))
    .addColumn('is_child', 'integer', (c) => c.notNull().defaultTo(0))
    .addColumn('restricted_at', TS)
    .addColumn('anonymised_at', TS)
    .addColumn('last_activity_at', TS)
    .addColumn('notified_inactivity_at', TS)
    .addColumn('inactivity_erased_at', TS)
    .addColumn('erasure_generation', 'integer', (c) => c.notNull().defaultTo(0))
    .execute();
  await index('principal_states_ref', 'principal_states', ['principal_type', 'principal_id'], true);

  await principal(base(table('guardians')))
    .addColumn('guardian_type', 'varchar(191)', (c) => c.notNull())
    .addColumn('guardian_id', 'varchar(191)', (c) => c.notNull())
    .addColumn('kind', 'varchar(32)', (c) => c.notNull())
    .addColumn('verification_method', 'varchar(32)', (c) => c.notNull())
    .addColumn('verification_ref', 'varchar(255)')
    .addColumn('verified_at', TS)
    .execute();
  await index('guardians_ref', 'guardians', ['principal_type', 'principal_id']);

  await principal(base(table('nominees')))
    .addColumn('name', 'varchar(255)', (c) => c.notNull())
    .addColumn('contact', 'varchar(255)', (c) => c.notNull())
    .addColumn('added_at', TS, (c) => c.notNull())
    .addColumn('revoked_at', TS)
    .execute();

  await principal(base(table('data_requests')))
    .addColumn('type', 'varchar(32)', (c) => c.notNull())
    .addColumn('status', 'varchar(32)', (c) => c.notNull())
    .addColumn('actor', 'varchar(16)', (c) => c.notNull())
    .addColumn('identity_method', 'varchar(64)', (c) => c.notNull())
    .addColumn('details', text)
    .addColumn('due_at', TS, (c) => c.notNull())
    .addColumn('rejected_reason', 'varchar(32)')
    .addColumn('rejected_note', text)
    .addColumn('response', large)
    .addColumn('progress', large)
    .addColumn('overdue_notified_at', TS)
    .addColumn('completed_at', TS)
    .execute();
  await index('data_requests_ref', 'data_requests', ['principal_type', 'principal_id']);
  await index('data_requests_due', 'data_requests', ['status', 'due_at']);

  await principal(base(table('holds')))
    .addColumn('kind', 'varchar(32)', (c) => c.notNull())
    .addColumn('law_ref', 'varchar(255)')
    .addColumn('scope', text)
    .addColumn('until', TS)
    .addColumn('resource', text)
    .addColumn('resource_hash', 'varchar(64)')
    .execute();
  await index('holds_ref', 'holds', ['principal_type', 'principal_id']);

  await principal(base(table('processing_logs')))
    .addColumn('actor', 'varchar(191)')
    .addColumn('action', 'varchar(16)', (c) => c.notNull())
    .addColumn('purpose_key', 'varchar(191)')
    .addColumn('resource', 'varchar(512)')
    .addColumn('fields', text)
    .addColumn('at', TS, (c) => c.notNull())
    .execute();
  await index('processing_logs_ref', 'processing_logs', ['principal_type', 'principal_id', 'at']);

  await principal(base(table('sharing_logs')))
    .addColumn('recipient_id', 'varchar(191)', (c) => c.notNull())
    .addColumn('recipient_kind', 'varchar(16)', (c) => c.notNull())
    .addColumn('data_items', text, (c) => c.notNull())
    .addColumn('purpose_key', 'varchar(191)')
    .addColumn('at', TS, (c) => c.notNull())
    .execute();
  await index('sharing_logs_ref', 'sharing_logs', ['principal_type', 'principal_id']);

  await base(table('breaches'))
    .addColumn('aware_at', TS, (c) => c.notNull())
    .addColumn('occurred_at', TS)
    .addColumn('kind', 'varchar(32)', (c) => c.notNull())
    .addColumn('description', text, (c) => c.notNull())
    .addColumn('location', text)
    .addColumn('likely_impact', text)
    .addColumn('data_items', text)
    .addColumn('affected_count', 'integer')
    .addColumn('initial_notice_at', TS)
    .addColumn('report_due_at', TS, (c) => c.notNull())
    .addColumn('extension_until', TS)
    .addColumn('reported_at', TS)
    .addColumn('cause', text)
    .addColumn('mitigation', text)
    .addColumn('remediation', text)
    .addColumn('findings', text)
    .addColumn('status', 'varchar(16)', (c) => c.notNull())
    .addColumn('due_soon_notified_at', TS)
    .addColumn('overdue_notified_at', TS)
    .execute();

  await principal(base(table('breach_notifications')))
    .addColumn('breach_id', 'varchar(26)', (c) => c.notNull())
    .addColumn('channel', 'varchar(16)', (c) => c.notNull())
    .addColumn('content', text, (c) => c.notNull())
    .addColumn('sent_at', TS, (c) => c.notNull())
    .execute();
  await index('breach_notifications_breach', 'breach_notifications', ['breach_id']);

  await principal(base(table('notice_deliveries')))
    .addColumn('notice_id', 'varchar(26)', (c) => c.notNull())
    .addColumn('channel', 'varchar(32)', (c) => c.notNull())
    .addColumn('sent_at', TS, (c) => c.notNull())
    .addColumn('acknowledged_at', TS)
    .execute();
  await index('notice_deliveries_once', 'notice_deliveries', ['notice_id', 'principal_type', 'principal_id'], true);

  // What has been erased, so each resource is erased once (H-6).
  await principal(base(table('erasures')))
    .addColumn('source', 'varchar(191)', (c) => c.notNull())
    .addColumn('resource', text, (c) => c.notNull())
    .addColumn('resource_hash', 'varchar(64)', (c) => c.notNull())
    .addColumn('request_id', 'varchar(26)')
    .addColumn('erased_at', TS, (c) => c.notNull())
    .addColumn('generation', 'integer', (c) => c.notNull().defaultTo(0))
    .execute();

  await base(table('markers'))
    .addColumn('key', 'varchar(191)', (c) => c.notNull().unique())
    .addColumn('at', TS, (c) => c.notNull())
    .execute();
}

/** MySQL installs from 0.1.0 have `text` (64 KB) columns: widen them to `longtext`. */
async function widenToLongtext(db: Kysely<any>, prefix: string, tableName: string, columns: string[]): Promise<void> {
  const { rows } = await sql<{ name: string }>`select column_name as name from information_schema.columns
    where table_schema = database() and table_name = ${prefix + tableName} and data_type = 'text'`.execute(db);
  for (const { name } of rows) {
    if (columns.includes(name)) await db.schema.alterTable(tableName).modifyColumn(name, sql`longtext`).execute();
  }
}

/**
 * Add columns that a 0.1.0 install lacks (integers default to 0). Tries each and ignores
 * "already exists": introspection can see same-named tables in other schemas.
 */
async function addMissing(db: Kysely<any>, name: string, columns: [string, string][]): Promise<void> {
  for (const [column, type] of columns) {
    try {
      await db.schema.alterTable(name)
        .addColumn(column, type as 'integer', (c) => (type === 'integer' ? c.notNull().defaultTo(0) : c)).execute();
    } catch (error) {
      const e = error as { code?: string; errno?: number; message?: string };
      // Postgres 42701, MySQL ER_DUP_FIELDNAME, SQLite "duplicate column name".
      if (!(e.code === '42701' || e.errno === 1060 || /duplicate column/i.test(String(e.message)))) throw error;
    }
  }
}

/** Add nullable columns that may already exist. */
async function addNullable(db: Kysely<any>, name: string, columns: [string, string][]): Promise<void> {
  for (const [column, type] of columns) {
    try {
      await db.schema.alterTable(name).addColumn(column, type as 'text').execute();
    } catch (error) {
      const e = error as { code?: string; errno?: number; message?: string };
      if (!(e.code === '42701' || e.errno === 1060 || /duplicate column/i.test(String(e.message)))) throw error;
    }
  }
}

/** The key notice versions are counted under: one locale and one set of purposes. */
export function noticeScopeHash(locale: string, purposeKeys: string[]): string {
  return createHash('sha256').update(`${locale}\n${[...new Set(purposeKeys)].sort().join(',')}`).digest('hex');
}

async function backfillScopeHash(db: Kysely<any>): Promise<void> {
  for (;;) {
    const batch = await db.selectFrom('notices').select(['id', 'locale', 'purpose_keys']).where('scope_hash', 'is', null).limit(500).execute();
    if (batch.length === 0) return;
    for (const n of batch) {
      await db.updateTable('notices').set({ scope_hash: noticeScopeHash(n.locale, JSON.parse(n.purpose_keys)) }).where('id', '=', n.id).execute();
    }
  }
}

/** Drop an index if it exists (MySQL needs the table name and has no IF EXISTS). */
async function dropIndex(db: Kysely<any>, mysql: boolean, prefix: string, name: string, tableName: string): Promise<void> {
  if (!mysql) {
    await db.schema.dropIndex(`${prefix}${name}`).ifExists().execute();
    return;
  }
  try {
    await db.schema.dropIndex(`${prefix}${name}`).on(tableName).execute();
  } catch (error) {
    if ((error as { errno?: number }).errno !== 1091) throw error;   // ER_CANT_DROP_FIELD_OR_KEY: not there
  }
}

/** Split each 0.1.0 JSON-scope Rule 8(3) hold into one row per resource (split rows have a resource). */
async function splitHolds(db: Kysely<any>): Promise<void> {
  let after = '';
  for (;;) {
    const batch = await db.selectFrom('holds').selectAll().where('kind', '=', 'rule_8_3').where('resource_hash', 'is', null)
      .where('scope', 'is not', null).where('id', '>', after).orderBy('id').limit(500).execute();
    if (batch.length === 0) return;
    for (const hold of batch) {
      after = hold.id;
      const scope: unknown = JSON.parse(hold.scope);
      const resources = Array.isArray(scope) ? [...new Set(scope.map(String))] : [];
      if (resources.length === 0) continue;
      const hash = (r: string) => createHash('sha256').update(r).digest('hex');
      await db.transaction().execute(async (trx) => {
        await trx.updateTable('holds').set({ resource: resources[0], resource_hash: hash(resources[0]!), scope: JSON.stringify([resources[0]]) })
          .where('id', '=', hold.id).execute();
        for (const resource of resources.slice(1)) {
          await trx.insertInto('holds').values({ ...hold, id: ulid(), resource, resource_hash: hash(resource), scope: JSON.stringify([resource]) }).execute();
        }
      });
    }
  }
}
