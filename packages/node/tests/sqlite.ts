import { createRequire } from 'node:module';

// Loaded at runtime, not imported: Vite on Node 22 doesn't know node:sqlite is a built-in
// and refuses to bundle it when the widget tests (browser environment) start this server.
const { DatabaseSync } = createRequire(import.meta.url)('node:sqlite') as typeof import('node:sqlite');
import { Kysely, SqliteDialect } from 'kysely';

/** Kysely on Node's built-in SQLite: no native modules to compile. */
export function sqliteDb(): Kysely<any> {
  const raw = new DatabaseSync(':memory:');
  const database = {
    close: () => raw.close(),
    prepare(sql: string) {
      const stmt = raw.prepare(sql);
      return {
        reader: stmt.columns().length > 0,
        all: (params: any[]) => stmt.all(...params),
        run: (params: any[]) => {
          const r = stmt.run(...params);
          return { changes: r.changes, lastInsertRowid: r.lastInsertRowid };
        },
        iterate: (params: any[]) => stmt.iterate(...params),
      };
    },
  };
  return new Kysely<any>({ dialect: new SqliteDialect({ database: database as any }) });
}
