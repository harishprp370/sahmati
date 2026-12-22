import { sql } from 'kysely';
import { describe, expect, it } from 'vitest';
import { createSahmati, SCHEMA_VERSION } from '../src/index.js';
import { createSchema010 } from './fixtures/schema-0.1.0.js';
import { encryptV1 } from './fixtures/legacy.js';
import { sqliteDb } from './sqlite.js';

// Section 2 item 1: schema versions. Runs on SQLite, and on MySQL and Postgres in CI.
const config = {
  contact: 'Privacy Desk, privacy@example.test',
  urls: { withdraw: 'https://example.test/c', rights: 'https://example.test/r' },
  purposes: { account: { name: 'Account', description: 'Test purpose.', basis: 'legitimate_use' as const, legitimate_use: 'voluntary' as const, data_items: ['email'] } },
};
const T = '2027-06-01T10:00:00.000Z';
const stamps = (id: string) => ({ id, created_at: T, updated_at: T, principal_type: 'user', principal_id: '1' });

describe('schema versions', () => {
  it('upgrades a 0.1.0 database and keeps its data', async () => {
    const db = sqliteDb();
    await createSchema010(db);
    await db.insertInto('sahmati_principal_states').values({ ...stamps('01J0000000000000000000000S'), is_child: 0 }).execute();
    await db.insertInto('sahmati_holds').values({
      ...stamps('01J0000000000000000000000H'), kind: 'rule_8_3', law_ref: 'DPDP Rules 2025, rule 8(3)',
      scope: JSON.stringify(['a/1', 'a/2']), until: '2028-06-01T10:00:00Z',
    }).execute();
    const response = JSON.stringify({ contact: 'x', export: { personal_data: { db: { email: 'a@example.test' } } } });
    await db.insertInto('sahmati_data_requests').values({
      ...stamps('01J0000000000000000000000R'), type: 'access', status: 'completed', actor: 'self', identity_method: 'session',
      due_at: T, response: encryptV1('k', response), completed_at: T,
    }).execute();

    const s = createSahmati({ db, config, encryptionKey: 'k' });
    await s.migrate();
    await s.migrate();   // a second run changes nothing

    const version = await db.selectFrom('sahmati_schema_version').selectAll().execute();
    expect(version.map((v: any) => [v.id, Number(v.version)])).toEqual([['sahmati', SCHEMA_VERSION]]);
    expect((await db.selectFrom('sahmati_principal_states').selectAll().executeTakeFirstOrThrow()).erasure_generation).toBe(0);
    const holds = await db.selectFrom('sahmati_holds').select('resource').orderBy('resource').execute();
    expect(holds.map((h: any) => h.resource)).toEqual(['a/1', 'a/2']);
    expect((await s.requests.find('01J0000000000000000000000R')).export_state).toBe('available');

    // Tables 0.1.0 did not have work, and so does an erasure end to end.
    s.personalData.register('db', { principalType: 'user', erase: async () => ['users/1'] });
    const erasure = await s.requests.complete((await s.requests.open({ id: 1 }, 'erasure', 'session')).id);
    expect(erasure.status).toBe('completed');
    expect(await db.selectFrom('sahmati_erasures').select('resource').execute()).toEqual([{ resource: 'users/1' }]);

    if (process.env.SAHMATI_TEST_DB === 'mysql') {
      const { rows } = await sql<{ type: string }>`select data_type as type from information_schema.columns
        where table_schema = database() and table_name = 'sahmati_data_requests' and column_name in ('response', 'progress')`.execute(db);
      expect(rows.map((r) => r.type)).toEqual(['longtext', 'longtext']);
    }
  });

  it('runs only the steps a database has not had', async () => {
    const db = sqliteDb();
    const s = createSahmati({ db, config });
    await s.migrate();
    // A hold that looks like 0.1.0 data, added after the split step ran: left alone now.
    await db.insertInto('sahmati_holds').values({
      ...stamps('01J0000000000000000000000H'), kind: 'rule_8_3', law_ref: null, scope: JSON.stringify(['a/1', 'a/2']), until: null,
    }).execute();
    await s.migrate();
    expect(await db.selectFrom('sahmati_holds').select('id').execute()).toHaveLength(1);

    // A later version of Sahmati may have migrated further; this one leaves it be.
    await db.updateTable('sahmati_schema_version').set({ version: SCHEMA_VERSION + 1 }).execute();
    await s.migrate();
    expect(Number((await db.selectFrom('sahmati_schema_version').select('version').executeTakeFirstOrThrow()).version)).toBe(SCHEMA_VERSION + 1);
  });

  it('migrates safely from several processes at once', async () => {
    const db = sqliteDb();
    await createSchema010(db);
    const make = () => createSahmati({ db, config });
    await Promise.all([make().migrate(), make().migrate(), make().migrate()]);
    expect(Number((await db.selectFrom('sahmati_schema_version').select('version').executeTakeFirstOrThrow()).version)).toBe(SCHEMA_VERSION);
  });
});
