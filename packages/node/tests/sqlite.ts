import { DatabaseSync } from 'node:sqlite';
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
