import { createRequire } from 'node:module';
import { Kysely, SqliteDialect } from 'kysely';

const require = createRequire(import.meta.url);

/** A fresh in-memory SQLite database (node:sqlite, no native build). */
export function sqliteDb(): Kysely<any> {
  const { DatabaseSync } = require('node:sqlite') as typeof import('node:sqlite');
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
