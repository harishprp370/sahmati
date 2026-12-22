import { describe, expect, it } from 'vitest';
import { createSahmati } from '../src/index.js';
import { sqliteDb } from './sqlite.js';

// Review phase 3 (1.5): one log hold per resource, retention that doesn't rescan, paged scans.
const config = {
  contact: 'Privacy Desk, privacy@example.test',
  urls: { withdraw: 'https://example.test/c', rights: 'https://example.test/r' },
  purposes: {
    account: { name: 'Account', description: 'Test purpose.', basis: 'legitimate_use' as const, legitimate_use: 'voluntary' as const, data_items: ['email'] },
    marketing: { name: 'Marketing', basis: 'consent' as const, data_items: ['email'], description: 'Offers.', retention_days: 30 },
  },
};

async function setup(db = sqliteDb()) {
  let now = new Date('2027-06-01T10:00:00Z');
  const s = createSahmati({ db, config, clock: { now: () => now } });
  await s.migrate();
  return { s, db, advanceDays: (d: number) => (now = new Date(now.getTime() + d * 86_400_000)) };
}

describe('review 1.5', () => {
  it('keeps one Rule 8(3) hold per resource and extends only that one', async () => {
    const { s, db, advanceDays } = await setup();
    await s.log({ id: 1 }, 'read', 'account', 'orders/1');
    advanceDays(30);
    await s.log({ id: 1 }, 'read', 'account', 'orders/2');
    await s.log({ id: 1 }, 'read', 'account', 'orders/2');
    const rows = await db.selectFrom('sahmati_holds').selectAll().orderBy('resource').execute();
    expect(rows.map((r: any) => r.resource)).toEqual(['orders/1', 'orders/2']);
    expect(rows[1]!.until > rows[0]!.until).toBe(true);
    expect(await s.holds.isHeld({ id: 1 }, 'orders/1')).toBe(true);
    expect(await s.holds.isHeld({ id: 1 }, 'orders/3')).toBe(false);
  });

  it('splits 0.1.0 JSON log holds into one row per resource on migrate', async () => {
    const { s, db } = await setup();
    await db.insertInto('sahmati_holds').values({
      id: '01J00000000000000000000000', created_at: '2027-06-01T10:00:00Z', updated_at: '2027-06-01T10:00:00Z',
      principal_type: 'user', principal_id: '9', kind: 'rule_8_3', law_ref: 'DPDP Rules 2025, rule 8(3)',
      scope: JSON.stringify(['a/1', 'a/2', 'a/3']), until: '2028-06-01T10:00:00Z',
    }).execute();
    await db.deleteFrom('sahmati_schema_version').execute();   // as installed before schema versions
    await s.migrate();
    await s.migrate();   // idempotent
    const rows = await db.selectFrom('sahmati_holds').selectAll().where('principal_id', '=', '9').orderBy('resource').execute();
    expect(rows.map((r: any) => [r.resource, JSON.parse(r.scope)])).toEqual([['a/1', ['a/1']], ['a/2', ['a/2']], ['a/3', ['a/3']]]);
  });

  it('reports each withdrawal once and skips handled ones in SQL on later runs', async () => {
    const { s, advanceDays } = await setup();
    await s.notices.publish(['marketing']);
    const people = 1200;   // more than one page of 500
    for (let id = 1; id <= people; id++) {
      await s.consents.grant({ id }, 'marketing');
      await s.consents.withdraw({ id }, 'marketing');
    }
    advanceDays(31);
    expect(await s.retention.purposeRetention()).toBe(people);
    expect(await s.retention.purposeRetention()).toBe(0);
  }, 120_000);   // 2,400 inserts: slow on a networked MySQL/Postgres
  it('only passes people to the erase handlers when a hold has ended (review 1.9)', async () => {
    const { s, advanceDays } = await setup();
    const calls: string[] = [];
    const data = new Map([['1', ['a/1', 'b/1']], ['2', ['a/2']]]);
    s.personalData.register('records', {
      principalType: 'user',
      erase: async (ref, skip) => {
        calls.push(ref.id);
        const out: string[] = [];
        for (const r of data.get(ref.id) ?? []) if (!(await skip(r))) out.push(r);
        return out;
      },
    });
    await s.holds.add({ type: 'user', id: '1' }, 'legal', 'court order', new Date('2027-09-01T00:00:00Z'), ['b/1']);
    for (const id of ['1', '2']) await s.requests.complete((await s.requests.open({ type: 'user', id }, 'erasure', 'otp')).id);
    calls.length = 0;
    await s.retention.eraseReleased();
    await s.retention.eraseReleased();
    expect(calls).toEqual([]);   // 1 is held, 2 is anonymised: nobody is scanned
    advanceDays(120);   // the hold has ended
    expect(await s.retention.eraseReleased()).toBe(1);
    expect(calls).toEqual(['1']);
    expect(await s.principals.state({ type: 'user', id: '1' })).toMatchObject({ anonymised_at: expect.any(String) });
    await s.retention.eraseReleased();
    expect(calls).toEqual(['1']);
  });
});
