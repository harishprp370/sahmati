import 'server-only';
import { mkdirSync } from 'node:fs';
import path from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import { type Generated, Kysely, SqliteDialect } from 'kysely';

/** The demo's own tables. Sahmati adds its sahmati_* tables to the same database. */
export interface DemoDatabase {
  users: { id: Generated<number>; name: string; email: string; phone: string | null; created_at: string };
}

/**
 * SQLite through Node's built-in node:sqlite, so the demo needs no native build. A real app passes
 * its own Kysely (Postgres, MySQL or SQLite) to createSahmati().
 */
export function openDb(file = path.join(process.cwd(), 'data', 'demo.sqlite')): Kysely<DemoDatabase> {
  mkdirSync(path.dirname(file), { recursive: true });
  const raw = new DatabaseSync(file);
  raw.exec('PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 5000;');
  const database = {
    close: () => raw.close(),
    prepare(sql: string) {
      const stmt = raw.prepare(sql);
      return {
        reader: stmt.columns().length > 0,
        all: (params: unknown[]) => stmt.all(...(params as never[])),
        run: (params: unknown[]) => {
          const r = stmt.run(...(params as never[]));
          return { changes: r.changes, lastInsertRowid: r.lastInsertRowid };
        },
        iterate: (params: unknown[]) => stmt.iterate(...(params as never[])),
      };
    },
  };
  return new Kysely<DemoDatabase>({ dialect: new SqliteDialect({ database: database as never }) });
}
