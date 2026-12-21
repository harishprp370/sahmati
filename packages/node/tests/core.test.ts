import { describe, expect, it } from 'vitest';
import { createSahmati, SahmatiError } from '../src/index.js';
import { requireConsent } from '../src/express.js';
import { sqliteDb } from './sqlite.js';

const config = {
  contact: 'Privacy Desk, privacy@example.test',
  urls: { withdraw: 'https://example.test/c', rights: 'https://example.test/r' },
  purposes: {
    account: { name: 'Account', basis: 'legitimate_use' as const, legitimate_use: 'voluntary' as const, data_items: ['email'] },
    marketing: { name: 'Marketing', basis: 'consent' as const, data_items: ['email'], description: 'Offers by email.' },
  },
  processors: { mailer: { name: 'Mailer', purposes: ['marketing'] } },
};

async function setup() {
  let now = new Date('2027-06-01T10:00:00Z');
  const db = sqliteDb();
  const s = createSahmati({ db, config, clock: { now: () => now }, encryptionKey: 'k' });
  await s.migrate();
  return { s, db, advance: (h: number) => (now = new Date(now.getTime() + h * 3_600_000)) };
}

describe('core', () => {
  it('rejects bad config at start-up', () => {
    expect(() => createSahmati({ db: sqliteDb(), config: { ...config, requests: { response_days: 120 } } })).toThrow(SahmatiError);
  });

  it('keeps people of different types apart (User 5 is not Admin 5)', async () => {
    const { s } = await setup();
    await s.notices.publish(['marketing']);
    await s.consents.grant({ type: 'user', id: '5' }, 'marketing');
    expect(await s.has({ type: 'user', id: 5 }, 'marketing')).toBe(true);
    expect(await s.has({ type: 'admin', id: 5 }, 'marketing')).toBe(false);
  });

  it('withdraws once even on a double click', async () => {
    const { s } = await setup();
    await s.notices.publish(['marketing']);
    await s.consents.grant({ id: 1 }, 'marketing');
    const [a, b] = await Promise.all([s.consents.withdraw({ id: 1 }, 'marketing'), s.consents.withdraw({ id: 1 }, 'marketing')]);
    expect([a, b].filter(Boolean)).toHaveLength(1);
  });

  it('unknown purpose: has() is false, grant() throws UNKNOWN_PURPOSE', async () => {
    const { s } = await setup();
    expect(await s.has({ id: 1 }, 'nope')).toBe(false);
    await expect(s.consents.grant({ id: 1 }, 'nope')).rejects.toMatchObject({ code: 'UNKNOWN_PURPOSE' });
  });

  it('encrypts access exports at rest and wipes them on erasure', async () => {
    const { s, db } = await setup();
    s.personalData.register('profile', {
      export: (ref) => ({ email: `u${ref.id}@example.test` }),
      erase: async (ref, isHeld) => ((await isHeld(`users/${ref.id}`)) ? [] : [`users/${ref.id}`]),
    });
    const access = await s.requests.open({ id: 7 }, 'access', 'session');
    const done = await s.requests.complete(access.id);
    expect(done.response?.export.personal_data.profile.email).toBe('u7@example.test');
    const raw = await db.selectFrom('sahmati_data_requests').select('response').where('id', '=', access.id).executeTakeFirst();
    expect(raw!.response).toMatch(/^enc:v1:/);
    expect(raw!.response).not.toContain('u7@example.test');

    const erasure = await s.requests.open({ id: 7 }, 'erasure', 'session');
    const erased = await s.requests.complete(erasure.id);
    expect(erased.response?.erased).toEqual(['users/7']);
    expect((await s.requests.find(access.id)).response?.export).toBe('erased');
  });

  it('a rejected erasure lifts the restriction; closed requests cannot change', async () => {
    const { s } = await setup();
    const r = await s.requests.open({ id: 3 }, 'erasure', 'session');
    expect(await s.has({ id: 3 }, 'account')).toBe(false);
    await s.requests.reject(r.id, 'unverifiable');
    expect(await s.has({ id: 3 }, 'account')).toBe(true);
    await expect(s.requests.complete(r.id)).rejects.toMatchObject({ code: 'REQUEST_CLOSED' });
    await expect(s.requests.start(r.id)).rejects.toMatchObject({ code: 'REQUEST_CLOSED' });
    expect((await s.requests.find(r.id)).status).toBe('rejected');
  });

  it('a purpose hold keeps that purpose running during a restriction (R-2)', async () => {
    const { s } = await setup();
    await s.holds.add({ id: 4 }, 'legal', 'Tax law', null, ['purpose:account']);
    await s.requests.open({ id: 4 }, 'erasure', 'session');
    expect(await s.has({ id: 4 }, 'account')).toBe(true);
  });

  it('a listener that throws does not break the caller', async () => {
    const { s } = await setup();
    const errors: unknown[] = [];
    s.events.onError((e) => errors.push(e));
    s.on('notice.published', () => { throw new Error('boom'); });
    await expect(s.notices.publish(['marketing'])).resolves.toBeTruthy();
    expect(errors).toHaveLength(1);
  });

  it('re-notice reaches each person once, and a failed send can be retried', async () => {
    const { s } = await setup();
    const n = await s.notices.publish(['marketing']);
    await expect(s.notices.deliver(n, [{ id: 1 }], 'email', () => { throw new Error('smtp'); })).rejects.toThrow('smtp');
    expect(await s.notices.deliver(n, [{ id: 1 }, { id: 2 }])).toBe(2);
    expect(await s.notices.deliver(n, [{ id: 1 }, { id: 2 }])).toBe(0);
  });

  it('breach notice must cover Rule 7(1)(a)–(e); extension re-arms reminders', async () => {
    const { s, advance } = await setup();
    const b = await s.breaches.record({ kind: 'confidentiality', description: 'Leaked backup' });
    await expect(s.breaches.notify(b.id, { id: 1 }, 'email', { description: 'x' })).rejects.toMatchObject({ code: 'NOTIFICATION_INCOMPLETE' });
    advance(73);
    expect((await s.checkDeadlines()).breaches).toBe(1);
    await s.breaches.extend(b.id, new Date('2027-06-10T10:00:00Z'));
    expect((await s.checkDeadlines()).breaches).toBe(0);
    await expect(s.breaches.extend(b.id, new Date('2027-06-02T10:00:00Z'))).rejects.toThrow();
  });

  it('express requireConsent: 403 without consent, next() with it', async () => {
    const { s } = await setup();
    await s.notices.publish(['marketing']);
    const guard = requireConsent(s, 'marketing');
    const run = (user: unknown) => new Promise<number>((resolve) => {
      const res: any = { status: (c: number) => ({ json: () => resolve(c) }) };
      guard({ user } as any, res, () => resolve(200));
    });
    expect(await run({ id: 9 })).toBe(403);
    await s.consents.grant({ id: 9 }, 'marketing');
    expect(await run({ id: 9 })).toBe(200);
    expect(await run(undefined)).toBe(403);
  });
});
