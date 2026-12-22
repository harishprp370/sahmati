import type { Kysely, Transaction } from 'kysely';
import type { SahmatiConfig } from './config.js';
import type { SahmatiDatabase } from './db/schema.js';
import { Events } from './events.js';
import { type Clock, iso, ulid } from './support.js';

export type Db = Kysely<SahmatiDatabase> | Transaction<SahmatiDatabase>;

/** Shared by every manager. */
export interface Context {
  db: Kysely<SahmatiDatabase>;
  config: SahmatiConfig;
  clock: Clock;
  events: Events;
}

export function now(ctx: Context): Date {
  return ctx.clock.now();
}

/** id, created_at, updated_at for a new row. */
export function stamps(ctx: Context): { id: string; created_at: string; updated_at: string } {
  const at = ctx.clock.now();
  return { id: ulid(at.getTime()), created_at: iso(at), updated_at: iso(at) };
}

export { Events };

/**
 * Insert a row guarded by a unique index; false if it already exists.
 * Works on every database (no dialect-specific ON CONFLICT).
 */
export async function insertOnce(db: Db, table: 'notice_deliveries' | 'markers' | 'erasures' | 'purposes', row: Record<string, unknown>): Promise<boolean> {
  try {
    await (db as Kysely<any>).insertInto(table).values(row).execute();
    return true;
  } catch (error) {
    if (isDuplicate(error)) return false;
    throw error;
  }
}

/**
 * A unique-key violation, by driver error code: PostgreSQL 23505, MySQL ER_DUP_ENTRY (1062),
 * SQLite SQLITE_CONSTRAINT_UNIQUE / _PRIMARYKEY. Other constraint errors (NOT NULL, length,
 * foreign key) are real errors and are not reported as duplicates.
 */
export function isDuplicate(error: unknown): boolean {
  const e = error as { code?: unknown; errno?: unknown; errcode?: unknown; message?: unknown } | null;
  const code = String(e?.code ?? '');
  if (code === '23505' || code === 'ER_DUP_ENTRY' || e?.errno === 1062) return true;
  if (code === 'SQLITE_CONSTRAINT_UNIQUE' || code === 'SQLITE_CONSTRAINT_PRIMARYKEY') return true;
  if (e?.errcode === 2067 || e?.errcode === 1555) return true;   // node:sqlite extended codes
  // Drivers that give no specific code: only the unique-constraint message.
  return code === '' || code === 'SQLITE_CONSTRAINT' || code === 'ERR_SQLITE_ERROR'
    ? /UNIQUE constraint failed|duplicate key value|Duplicate entry/i.test(String(e?.message ?? error))
    : false;
}
