import { randomBytes } from 'node:crypto';
import express from 'express';
import type { AddressInfo } from 'node:net';
import { describe, expect, it } from 'vitest';
import { createSahmati, type EncryptionKey } from '../src/index.js';
import { sahmatiRouter } from '../src/express.js';
import { encryptV1 } from './fixtures/legacy.js';
import { sqliteDb } from './sqlite.js';

// Node review 1.4: encryption key ids, previous keys, unreadable exports, re-encryption.
const config = {
  contact: 'Privacy Desk, privacy@example.test',
  urls: { withdraw: 'https://example.test/c', rights: 'https://example.test/r' },
  purposes: { account: { name: 'Account', description: 'Test purpose.', basis: 'legitimate_use' as const, legitimate_use: 'voluntary' as const, data_items: ['email'] } },
};

function make(db: ReturnType<typeof sqliteDb>, encryptionKey?: EncryptionKey, previousEncryptionKeys?: EncryptionKey[]) {
  const s = createSahmati({ db, config, encryptionKey, previousEncryptionKeys });
  const rows = new Set(['users/1']);
  s.personalData.register('db', {
    principalType: 'user',
    export: () => ({ email: 'a@example.test' }),
    erase: async (_ref, skip) => {
      const out: string[] = [];
      for (const r of [...rows]) if (!(await skip(r))) { rows.delete(r); out.push(r); }
      return out;
    },
  });
  return s;
}

async function exported(key?: EncryptionKey) {
  const db = sqliteDb();
  const s = make(db, key);
  await s.migrate();
  const access = await s.requests.complete((await s.requests.open({ id: 1 }, 'access', 'session')).id);
  return { db, id: access.id };
}

const stored = async (db: ReturnType<typeof sqliteDb>, id: string) =>
  (await db.selectFrom('sahmati_data_requests').select('response').where('id', '=', id).executeTakeFirstOrThrow()).response as string;

describe('encryption keys (1.4)', () => {
  it('writes a key id and reads with a previous key after rotation', async () => {
    const { db, id } = await exported('old-key');
    expect(await stored(db, id)).toMatch(/^enc:v2:[0-9a-f]{12}:/);
    const s = make(db, 'new-key', ['old-key']);
    expect((await s.requests.find(id)).response?.export.personal_data.db).toEqual({ email: 'a@example.test' });
    expect((await s.requests.forPrincipal({ id: 1 }))[0]).toMatchObject({ response: null, export_state: 'available' });
  });

  it('accepts a 32-byte key as raw bytes', async () => {
    const key = randomBytes(32);
    const { db, id } = await exported(key);
    expect((await make(db, key).requests.find(id)).export_state).toBe('available');
  });

  it('reads enc:v1 values written before key ids', async () => {
    const { db, id } = await exported();
    const plain = await stored(db, id);
    await db.updateTable('sahmati_data_requests').set({ response: encryptV1('legacy', plain) }).where('id', '=', id).execute();
    const s = make(db, 'new-key', ['legacy']);
    expect((await s.requests.find(id)).response?.export.personal_data.db).toEqual({ email: 'a@example.test' });
  });

  it.each([['another key', 'other'], ['no key at all', undefined]])('lists, GET / and erasure still work with %s', async (_label, key) => {
    const { db, id } = await exported('old-key');
    const s = make(db, key);
    expect((await s.requests.forPrincipal({ id: 1 }))[0]).toMatchObject({ id, export_state: 'unreadable', response: null });
    expect((await s.requests.find(id)).response).toEqual({ contact: config.contact, unreadable: true, export: 'unreadable' });

    const app = express();
    app.use(express.json());
    app.use((req, _res, next) => ((req as any).user = { id: 1 }, next()));
    app.use('/privacy', sahmatiRouter(s, { principal: (req) => (req as any).user }));
    const server = app.listen(0);
    const base = `http://127.0.0.1:${(server.address() as AddressInfo).port}/privacy`;
    try {
      const home = await fetch(`${base}/`);
      expect(home.status).toBe(200);
      expect(((await home.json()) as any).requests[0]).toMatchObject({ id, downloadable: false });
      expect(((await (await fetch(`${base}/requests/${id}`)).json()) as any).response).toEqual({ contact: config.contact, unreadable: true, export: 'unreadable' });
    } finally {
      server.close();
    }

    const erasure = await s.requests.complete((await s.requests.open({ id: 1 }, 'erasure', 'session')).id);
    expect(erasure.status).toBe('completed');
    expect(JSON.parse(await stored(db, id))).toEqual({ contact: config.contact, export: 'erased' });
    expect((await s.requests.forPrincipal({ id: 1 })).find((r) => r.id === id)?.export_state).toBe('erased');
  });

  it('re-encrypts stored responses with the current key', async () => {
    const { db, id } = await exported('old-key');
    const { id: lost } = await (async () => {
      const s = make(db, 'lost-key');
      return s.requests.complete((await s.requests.open({ id: 2 }, 'access', 'session')).id);
    })();
    const before = await stored(db, id);

    const s = make(db, 'new-key', ['old-key']);
    expect(await s.requests.reencrypt(1)).toEqual({ reencrypted: 1, unreadable: 1 });
    expect(await stored(db, id)).not.toBe(before);
    expect(await s.requests.reencrypt()).toEqual({ reencrypted: 0, unreadable: 1 });
    expect((await make(db, 'new-key').requests.find(id)).export_state).toBe('available');
    expect((await make(db, 'new-key').requests.find(lost)).export_state).toBe('unreadable');
    await expect(make(db).requests.reencrypt()).rejects.toThrow(/encryptionKey/);
  });
});
