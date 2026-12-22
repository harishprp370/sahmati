import { CamelCasePlugin } from 'kysely';
import { describe, expect, it } from 'vitest';
import { createSahmati } from '../src/index.js';
import { sqliteDb } from './sqlite.js';

// Node review, phase 1: items 1.2, 1.5, 1.6, 1.7, 1.8.
const config = {
  contact: 'Privacy Desk, privacy@example.test',
  urls: { withdraw: 'https://example.test/c', rights: 'https://example.test/r' },
  purposes: {
    account: { name: 'Account', description: 'Test purpose.', basis: 'legitimate_use' as const, legitimate_use: 'voluntary' as const, data_items: ['email'] },
    marketing: { name: 'Marketing', basis: 'consent' as const, data_items: ['email'], description: 'Offers by email.' },
  },
  processors: { mailer: { name: 'Mailer', purposes: ['account'] } },
  retention: { inactivity: { enabled: true, period_days: 30, notice_hours: 48 } },
};

async function setup(db = sqliteDb()) {
  let now = new Date('2028-01-01T00:00:00Z');
  const s = createSahmati({ db, config, clock: { now: () => now } });
  await s.migrate();
  const erased: any[] = [];
  s.events.on('principal.erased', (e) => void erased.push(e));
  const rows = new Set<string>();
  s.personalData.register('db', {
    principalType: 'user',
    erase: async (_ref, skip) => {
      const out: string[] = [];
      for (const r of [...rows]) if (!(await skip(r))) { rows.delete(r); out.push(r); }
      return out;
    },
  });
  return { s, erased, rows, advanceDays: (d: number) => (now = new Date(now.getTime() + d * 86_400_000)) };
}

describe('review phase 1', () => {
  it('ignores the caller\'s CamelCasePlugin (1.2)', async () => {
    const { s } = await setup(sqliteDb().withPlugin(new CamelCasePlugin()));
    const user = { type: 'user', id: '1' };
    await s.notices.publish(['marketing']);
    expect((await s.consents.grant(user, 'marketing')).action).toBe('grant');
    expect(await s.has(user, 'marketing')).toBe(true);

    await s.principals.markChild(user);
    expect(await s.principals.isChild(user)).toBe(true);
    await expect(s.consents.grant(user, 'marketing')).rejects.toMatchObject({ code: 'CHILD_NEEDS_GUARDIAN' });

    await s.requests.open(user, 'erasure', 'otp');
    expect(await s.principals.isRestricted(user)).toBe(true);
    expect(await s.has(user, 'account')).toBe(false);
  });

  it('refuses an erasure no source can carry out (1.5)', async () => {
    const { s, erased } = await setup();
    s.personalData.register('exports-only', { export: () => [] });
    const admin = { type: 'admin', id: '1' };
    const req = await s.requests.open(admin, 'erasure', 'otp');
    await expect(s.requests.complete(req.id)).rejects.toMatchObject({ code: 'NO_ERASURE_SOURCE' });
    expect((await s.requests.find(req.id)).status).toBe('open');
    expect(erased).toHaveLength(0);
    expect((await s.principals.state(admin))?.anonymised_at).toBeNull();
  });

  it('erases data that came back at a later request, and once per erasure (1.6)', async () => {
    const { s, rows } = await setup();
    rows.add('users/1');
    const r1 = await s.requests.complete((await s.requests.open({ id: 1 }, 'erasure', 'otp')).id);
    expect(r1.response?.erased).toEqual(['users/1']);

    rows.add('users/1');   // signed in again
    expect(await s.retention.eraseReleased()).toBe(0);   // the first erasure is over: no re-erasing by the job
    const r2 = await s.requests.complete((await s.requests.open({ id: 1 }, 'erasure', 'otp')).id);
    expect(r2.response?.erased).toEqual(['users/1']);
    expect((await s.principals.state({ id: 1 }))?.erasure_generation).toBe(2);
  });

  it('keeps an inactivity erasure going after new activity (1.7)', async () => {
    const { s, rows, erased, advanceDays } = await setup();
    const user = { id: 1 };
    await s.log(user, 'create', 'account', 'orders/1');   // held a year
    await s.principals.touch(user);
    rows.add('users/1').add('orders/1');
    advanceDays(28);
    await s.retention.run();
    advanceDays(2);
    await s.retention.run();
    expect(erased.map((e) => e.items)).toEqual([['users/1']]);

    await s.principals.touch(user);   // clears notified_inactivity_at, not the inactivity marker
    advanceDays(400);
    await s.retention.run();
    expect(erased.map((e) => e.items)).toEqual([['users/1'], ['orders/1']]);
    expect((await s.principals.state(user))?.anonymised_at).not.toBeNull();
  });

  it('claims an inactive person once when two servers run the job (1.7)', async () => {
    const { s, rows, erased, advanceDays } = await setup();
    await s.principals.touch({ id: 1 });
    rows.add('users/1');
    advanceDays(28);
    await s.retention.inactivityNotices();
    advanceDays(2);
    const counts = await Promise.all([s.retention.inactivityErasure(), s.retention.inactivityErasure()]);
    expect(counts.reduce((a, b) => a + b)).toBe(1);
    expect(erased).toHaveLength(1);
  });

  it('survives two first writes to a new person at once (1.8)', async () => {
    const { s } = await setup();
    const user = { id: 7 };
    await Promise.all([s.principals.touch(user), s.principals.markChild(user)]);
    const state = await s.principals.state(user);
    expect(state?.is_child).toBe(true);
    expect(state?.last_activity_at).not.toBeNull();
  });

  it('opens an erasure request and its restriction together, events after commit (1.8)', async () => {
    const { s } = await setup();
    const seen: string[] = [];
    s.on('*', async (e) => {
      if (e.event === 'request.opened') seen.push(`opened, restricted=${await s.principals.isRestricted({ id: 2 })}`);
    });
    await s.requests.open({ id: 2 }, 'erasure', 'otp');
    await new Promise((r) => setTimeout(r, 20));
    expect(seen).toEqual(['opened, restricted=true']);
  });

  it('upgrades a 0.1.0 erasures table to per-erasure keys (1.6)', async () => {
    const db = sqliteDb();
    await db.schema.createTable('sahmati_erasures')
      .addColumn('id', 'varchar(26)', (c) => c.primaryKey())
      .addColumn('created_at', 'varchar(30)', (c) => c.notNull()).addColumn('updated_at', 'varchar(30)', (c) => c.notNull())
      .addColumn('principal_type', 'varchar(191)', (c) => c.notNull()).addColumn('principal_id', 'varchar(191)', (c) => c.notNull())
      .addColumn('source', 'varchar(191)', (c) => c.notNull()).addColumn('resource', 'text', (c) => c.notNull())
      .addColumn('resource_hash', 'varchar(64)', (c) => c.notNull()).addColumn('request_id', 'varchar(26)')
      .addColumn('erased_at', 'varchar(30)', (c) => c.notNull()).execute();
    await db.schema.createIndex('sahmati_erasures_once').on('sahmati_erasures').columns(['principal_type', 'principal_id', 'resource_hash']).unique().execute();
    const old = { created_at: 'x', updated_at: 'x', principal_type: 'user', principal_id: '1', source: 'db', resource: 'users/1', resource_hash: 'h', request_id: null, erased_at: 'x' };
    await db.insertInto('sahmati_erasures').values({ ...old, id: 'a' }).execute();

    const { s } = await setup(db);
    await s.migrate();   // twice is fine
    await db.insertInto('sahmati_erasures').values({ ...old, id: 'b', generation: 1 }).execute();
    await expect(db.insertInto('sahmati_erasures').values({ ...old, id: 'c', generation: 1 }).execute()).rejects.toThrow();
    expect((await db.selectFrom('sahmati_erasures').select('generation').where('id', '=', 'a').executeTakeFirstOrThrow()).generation).toBe(0);
  });
});
