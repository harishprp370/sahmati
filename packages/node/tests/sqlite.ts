import { createRequire } from 'node:module';
import { randomBytes } from 'node:crypto';
import { Kysely, MysqlDialect, PostgresDialect, SqliteDialect } from 'kysely';

const require = createRequire(import.meta.url);

/**
 * A fresh, empty database for one test. SQLite in memory by default; set
 * SAHMATI_TEST_DB=postgres or mysql (and SAHMATI_TEST_DB_URL) to run on a real server:
 * each call then gets its own schema (Postgres) or database (MySQL).
 */
export function sqliteDb(): Kysely<any> {
  const driver = process.env.SAHMATI_TEST_DB ?? 'sqlite';
  if (driver === 'postgres') return postgresDb();
  if (driver === 'mysql') return mysqlDb();
  return memoryDb();
}

function memoryDb(): Kysely<any> {
  // Loaded at runtime, not imported: Vite on Node 22 doesn't know node:sqlite is a built-in
  // and refuses to bundle it when the widget tests (browser environment) start this server.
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

const name = () => `t_${randomBytes(6).toString('hex')}`;

function postgresDb(): Kysely<any> {
  const { Pool } = require('pg') as typeof import('pg');
  const url = process.env.SAHMATI_TEST_DB_URL ?? 'postgres://postgres:postgres@127.0.0.1:5432/sahmati';
  const schema = name();
  return new Kysely<any>({
    dialect: new PostgresDialect({
      pool: async () => {
        const admin = new Pool({ connectionString: url, max: 1 });
        await admin.query(`create schema ${schema}`);
        await admin.end();
        return new Pool({ connectionString: url, max: 4, options: `-c search_path=${schema}` });
      },
    }),
  });
}

function mysqlDb(): Kysely<any> {
  const mysql = require('mysql2') as typeof import('mysql2');
  const url = new URL(process.env.SAHMATI_TEST_DB_URL ?? 'mysql://root:root@127.0.0.1:3306/sahmati');
  const database = name();
  const base = { host: url.hostname, port: Number(url.port || 3306), user: decodeURIComponent(url.username), password: decodeURIComponent(url.password),
    allowPublicKeyRetrieval: true };   // CI's MySQL service over plain TCP; test credentials only
  return new Kysely<any>({
    dialect: new MysqlDialect({
      pool: async () => {
        const admin = mysql.createConnection(base).promise();
        await admin.query(`create database ${database} character set utf8mb4`);
        await admin.end();
        return mysql.createPool({ ...base, database, connectionLimit: 4 });
      },
    }),
  });
}
