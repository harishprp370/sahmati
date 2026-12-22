import { describe, expect, it } from 'vitest';
import { createSahmati } from '../src/index.js';
import { sqliteDb } from './sqlite.js';

// Review phase 2: erase-once (H-6) and resumable erasure (R-3).
const config = {
  contact: 'Privacy Desk, privacy@example.test',
  urls: { withdraw: 'https://example.test/c', rights: 'https://example.test/r' },
  purposes: { account: { name: 'Account', description: 'Test purpose.', basis: 'legitimate_use' as const, legitimate_use: 'voluntary' as const, data_items: ['email'] } },
  processors: { mailer: { name: 'Mailer', purposes: ['account'] } },
};

async function setup() {
  let now = new Date('2027-06-01T10:00:00Z');
  const s = createSahmati({ db: sqliteDb(), config, clock: { now: () => now } });
  await s.migrate();
  const events: any[] = [];
  s.events.on('principal.erased', (e) => void events.push(e));
  const calls: Record<string, number> = {};
  const source = (name: string, resources: string[], fail = () => false) => s.personalData.register(name, {
    erase: async (_ref, skip) => {
      calls[name] = (calls[name] ?? 0) + 1;
      if (fail()) throw new Error(`${name} is down`);
      const out: string[] = [];
      for (const r of resources) if (!(await skip(r))) out.push(r);
      return out;
    },
  });
  return { s, events, calls, source, advanceDays: (d: number) => (now = new Date(now.getTime() + d * 86_400_000)) };
}

describe('erasure', () => {
  it('erases each resource once and reports only newly released items (H-6)', async () => {
    const { s, events, source, advanceDays } = await setup();
    source('db', ['users/1', 'orders/1']);
    await s.log({ id: 1 }, 'create', 'account', 'orders/1');   // held a year (Rule 8(3))

    const req = await s.requests.open({ id: 1 }, 'erasure', 'otp');
    const done = await s.requests.complete(req.id);
    expect(done.response?.erased).toEqual(['users/1']);
    expect(events).toHaveLength(1);

    for (let i = 0; i < 3; i++) { advanceDays(1); await s.retention.run(); }
    expect(events).toHaveLength(1);   // nothing new: nothing emitted

    advanceDays(366);
    await s.retention.run();
    await s.retention.run();
    expect(events).toHaveLength(2);
    expect(events[1].items).toEqual(['orders/1']);
    expect(events[1].processors).toEqual([]);   // processors were told the first time
  });

  it('keeps the request in progress when a source fails, and retries only that source (R-3)', async () => {
    const { s, events, calls, source } = await setup();
    let down = true;
    source('db', ['users/1']);
    source('crm', ['crm/1'], () => down);
    let before = 0;
    s.personalData.onBeforeErase(() => void before++);

    const req = await s.requests.open({ id: 1 }, 'erasure', 'otp');
    await expect(s.requests.complete(req.id)).rejects.toThrow('crm is down');
    const stuck = await s.requests.find(req.id);
    expect(stuck.status).toBe('in_progress');
    expect(stuck.progress?.sources).toMatchObject({ db: { status: 'done' }, crm: { status: 'failed', error: 'crm is down' } });
    expect(await s.principals.isRestricted({ id: 1 })).toBe(true);
    expect(events).toHaveLength(0);

    down = false;
    const done = await s.requests.complete(req.id);
    expect(done.status).toBe('completed');
    expect(done.response?.erased).toEqual(['users/1', 'crm/1']);
    expect(calls).toEqual({ db: 1, crm: 2 });
    expect(before).toBe(1);   // identifiers captured once, before anything was erased
    expect(events).toHaveLength(1);
  });

  it('a retention run carries on past a person whose source fails', async () => {
    const { s, source, advanceDays } = await setup();
    const errors: unknown[] = [];
    s.events.onError((e) => void errors.push(e));
    let down = false;
    source('db', ['users/x', 'orders/x'], () => down);
    await s.log({ id: 1 }, 'create', 'account', 'orders/x');
    await s.requests.complete((await s.requests.open({ id: 1 }, 'erasure', 'otp')).id);

    down = true;
    advanceDays(400);
    await expect(s.retention.run()).resolves.toBeDefined();
    expect(errors).toHaveLength(1);
  });
});
