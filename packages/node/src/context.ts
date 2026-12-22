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

/** A unique-key violation (any driver). */
export function isDuplicate(error: unknown): boolean {
  return /unique|duplicate|constraint/i.test(String((error as Error)?.message ?? error));
}
