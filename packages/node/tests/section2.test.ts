import { describe, expect, it } from 'vitest';
import { createSahmati, type DeepPartial, type SahmatiConfig } from '../src/index.js';
import { isDuplicate } from '../src/context.js';
import { sqliteDb } from './sqlite.js';

// The review's section 2 (and the rest of 1.9): data, consent, router, requests, API shape.
const config = {
  contact: 'Privacy Desk, privacy@example.test',
  urls: { withdraw: 'https://example.test/c', rights: 'https://example.test/r' },
  purposes: {
    account: { name: 'Account', description: 'Run your account.', basis: 'legitimate_use' as const, legitimate_use: 'voluntary' as const, data_items: ['email'] },
    marketing: { name: 'Marketing', description: 'Offers.', basis: 'consent' as const, data_items: ['email'] },
  },
};

export async function setup(over: DeepPartial<SahmatiConfig> = {}, db = sqliteDb()) {
  let now = new Date('2027-06-01T10:00:00Z');
  const s = createSahmati({ db, config: { ...config, ...over } as DeepPartial<SahmatiConfig>, clock: { now: () => now }, encryptionKey: 'k'.repeat(32) });
  await s.migrate();
  const data = new Map<string, string[]>();
  s.personalData.register('records', {
    principalType: 'user',
    export: (ref) => data.get(ref.id) ?? [],
    erase: async (ref, skip) => {
      const out: string[] = [];
      for (const r of data.get(ref.id) ?? []) if (!(await skip(r))) out.push(r);
      return out;
    },
  });
  return { s, db, data, advanceDays: (d: number) => (now = new Date(now.getTime() + d * 86_400_000)) };
}

const u1 = { type: 'user', id: '1' };

describe('schema and data (2.2 – 2.7)', () => {
  it('2.2: only unique-key violations count as duplicates', async () => {
    const { db } = await setup();
    const row = { id: 'x', created_at: 'a', updated_at: 'a', key: 'k', at: 'a' };
    await db.insertInto('sahmati_markers').values(row).execute();
    const dup = await db.insertInto('sahmati_markers').values({ ...row, id: 'y' }).execute().catch((e) => e);
    const notNull = await db.insertInto('sahmati_markers').values({ ...row, id: 'z', key: null }).execute().catch((e) => e);
    expect(isDuplicate(dup)).toBe(true);
    expect(isDuplicate(notNull)).toBe(false);
  });

  it('2.3: an erasure clears request details, consent ip and user agent, and nominees', async () => {
    const { s, db } = await setup();
    await s.notices.publish(['marketing']);
    await s.consents.grant(u1, 'marketing', { ip: '10.0.0.1', user_agent: 'Firefox' });
    await s.requests.complete((await s.requests.open(u1, 'nomination', 'otp', { name: 'Asha', contact: 'asha@example.test' })).id);
    await s.requests.complete((await s.requests.open(u1, 'grievance', 'otp', { message: 'My phone is 98765' })).id);
    await s.requests.complete((await s.requests.open(u1, 'erasure', 'otp', { message: 'Delete me' })).id);

    const consents = await db.selectFrom('sahmati_consents').select(['ip', 'user_agent', 'action']).execute();
    expect(consents).toEqual([{ ip: null, user_agent: null, action: 'grant' }]);
    const details = await db.selectFrom('sahmati_data_requests').select('details').execute();
    expect(details.every((r: any) => r.details === null)).toBe(true);
    const nominees = await db.selectFrom('sahmati_nominees').select(['name', 'contact', 'revoked_at']).execute();
    expect(nominees).toEqual([{ name: '', contact: '', revoked_at: expect.any(String) }]);
  });

  it('2.4: access exports expire after requests.export_days', async () => {
    const { s, data, advanceDays } = await setup();
    data.set('1', ['r/1']);
    const req = await s.requests.complete((await s.requests.open(u1, 'access', 'session')).id);
    expect(req.export_state).toBe('available');
    advanceDays(29);
    expect((await s.retention.run()).exports_expired).toBe(0);
    advanceDays(2);
    expect((await s.retention.run()).exports_expired).toBe(1);
    expect((await s.retention.run()).exports_expired).toBe(0);
    const found = await s.requests.find(req.id);
    expect(found.response).toEqual({ contact: config.contact, export: 'expired' });
    expect(found.export_state).toBe('expired');
    expect((await s.requests.forPrincipal(u1))[0]!.export_state).toBe('expired');
  });

  it('2.5: prunes old logs, closed requests and ended holds only when configured', async () => {
    const { s, db, advanceDays } = await setup({ retention: { prune_after_days: 400 } } as any);
    await s.log(u1, 'read', 'account', 'orders/1');
    await s.requests.reject((await s.requests.open(u1, 'grievance', 'otp')).id, 'frivolous');
    const erasure = await s.requests.open({ type: 'user', id: '2' }, 'erasure', 'otp');
    await s.requests.reject(erasure.id, 'unverifiable');
    advanceDays(399);
    expect((await s.retention.run()).pruned).toBe(0);
    advanceDays(400 + 366);
    expect((await s.retention.run()).pruned).toBe(3);   // the log, its hold (ended a year after), the grievance
    expect(await db.selectFrom('sahmati_data_requests').select('type').execute()).toEqual([{ type: 'erasure' }]);
    expect(createSahmati({ db: sqliteDb(), config: { ...config, retention: { prune_after_days: 100 } } as any, skipValidation: true })
      .validateConfig().join(' ')).toMatch(/prune_after_days/);
  });

  it('2.6: a hold can be released, and the retention job then erases what it kept', async () => {
    const { s, data } = await setup();
    data.set('1', ['r/1']);
    const hold = await s.holds.add(u1, 'legal', 'court order');
    const req = await s.requests.complete((await s.requests.open(u1, 'erasure', 'otp')).id);
    expect(req.response!.erased).toEqual([]);
    expect(await s.retention.eraseReleased()).toBe(0);
    const released = await s.holds.release(hold.id);
    expect(released.until).not.toBeNull();
    expect(await s.holds.active(u1)).toEqual([]);
    expect(await s.retention.eraseReleased()).toBe(1);
    expect(await s.principals.state(u1)).toMatchObject({ anonymised_at: expect.any(String) });
    await expect(s.holds.release('nope')).rejects.toMatchObject({ code: 'NOT_FOUND' });
  });

  it('2.7: concurrent publishes get different versions', async () => {
    const { s } = await setup();
    const notices = await Promise.all([1, 2, 3].map(() => s.notices.publish(['marketing'])));
    expect(notices.map((n) => n.version).sort()).toEqual([1, 2, 3]);
    expect('scope_hash' in notices[0]!).toBe(false);
  });
});

describe('consent and identity (2.10 – 2.14)', () => {
  it('2.10: the latest record is the last one written, whatever the server clocks say', async () => {
    let now = new Date('2027-06-01T10:00:00Z');
    const db = sqliteDb();
    const a = createSahmati({ db, config, clock: { now: () => now } });
    await a.migrate();
    await a.notices.publish(['marketing']);
    await a.consents.grant(u1, 'marketing');
    now = new Date('2027-06-01T09:00:00Z');   // a server whose clock is an hour behind
    expect(await a.consents.withdraw(u1, 'marketing')).not.toBeNull();
    expect(await a.consents.state(u1, 'marketing')).toBe('withdrawn');
    expect(await a.consents.has(u1, 'marketing')).toBe(false);
  });

  it('2.11: has() reports errors instead of hiding them', async () => {
    const s = createSahmati({ db: sqliteDb(), config });   // not migrated: every query fails
    const errors: unknown[] = [];
    s.events.onError((e) => errors.push(e));
    expect(await s.consents.has(u1, 'marketing')).toBe(false);
    expect(errors).toHaveLength(1);
  });

  it('2.12: child_exemption must name the Fourth Schedule', () => {
    const errors = (exemption: string) => createSahmati({ db: sqliteDb(), skipValidation: true,
      config: { ...config, purposes: { ...config.purposes, marketing: { ...config.purposes.marketing, child_exemption: exemption } } } }).validateConfig();
    expect(errors('yes').join(' ')).toMatch(/child_exemption/);
    expect(errors('Fourth Schedule, Part A, item 4')).toEqual([]);
  });

  it('2.14: two servers withdrawing at once save one withdrawal', async () => {
    const db = sqliteDb();
    const [a, b] = [createSahmati({ db, config }), createSahmati({ db, config })];
    await a.migrate();
    await a.notices.publish(['marketing']);
    await a.consents.grant(u1, 'marketing');
    const events: string[] = [];
    for (const x of [a, b]) x.on('consent.withdrawn', (e) => void events.push(e.event));
    const results = await Promise.all([a.consents.withdraw(u1, 'marketing'), b.consents.withdraw(u1, 'marketing')]);
    expect(results.filter(Boolean)).toHaveLength(1);
    expect(events).toHaveLength(1);
    expect((await a.consents.history(u1)).map((c) => [c.action, c.seq])).toEqual([['grant', 1], ['withdraw', 2]]);
  });
});

describe('HTTP router and requests (2.15 – 2.19)', () => {
  it('2.15 / 2.16: limits consent changes per person and banner reads, with a pluggable limiter', async () => {
    const express = (await import('express')).default;
    const { sahmatiRouter } = await import('../src/express.js');
    const { s } = await setup();
    await s.notices.publish(['marketing']);
    const calls: string[] = [];
    const app = express();
    app.use((req, _res, next) => { (req as any).user = { id: '1' }; next(); });
    app.use(sahmatiRouter(s, { consentPurposes: ['marketing'], rateLimit: { consents: 2, limiter: (bucket, key, max) => { calls.push(`${bucket}|${key}|${max}`); return calls.length > 2; } } }));
    const server = await new Promise<any>((r) => { const x = app.listen(0, '127.0.0.1', () => r(x)); });
    const url = `http://127.0.0.1:${server.address().port}`;
    const post = () => fetch(`${url}/consents/marketing`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ action: 'grant' }) });
    expect((await post()).status).toBe(200);
    expect((await fetch(`${url}/banner`)).status).toBe(200);
    expect((await post()).status).toBe(429);
    server.close();
    expect(calls).toEqual(['consents|user|1|2', 'reads|ip|127.0.0.1|120', 'consents|user|1|2']);
  });

  it('2.18: recordChoices checks every choice before saving any', async () => {
    const { s } = await setup();
    await s.notices.publish(['marketing']);
    await expect(s.consents.recordChoices(u1, { marketing: true, account: false })).rejects.toMatchObject({ code: 'NOT_CONSENT_BASED' });
    expect(await s.consents.history(u1)).toEqual([]);
    const saved = await s.consents.recordChoices(u1, { marketing: true });
    expect(saved.map((c) => c.action)).toEqual(['grant']);
    expect((await s.consents.recordChoices(u1, { marketing: false })).map((c) => c.action)).toEqual(['withdraw']);   // C-10
  });

  it('2.19: caps open requests per person', async () => {
    const { s } = await setup({ requests: { max_open: 2 } } as any);
    await s.requests.open(u1, 'grievance', 'otp');
    const second = await s.requests.open(u1, 'grievance', 'otp');
    await expect(s.requests.open(u1, 'grievance', 'otp')).rejects.toMatchObject({ code: 'TOO_MANY_OPEN_REQUESTS' });
    await s.requests.reject(second.id, 'frivolous');
    await expect(s.requests.open(u1, 'grievance', 'otp')).resolves.toBeTruthy();
    const page = await s.requests.forPrincipal(u1, { limit: 2 });
    expect(page).toHaveLength(2);
    expect(await s.requests.forPrincipal(u1, { before: page[1]!.id })).toHaveLength(1);
  });
});

describe('breaches, requests, API shape (2.21 – 2.26)', () => {
  it('2.21: breaches go open → reported → closed', async () => {
    const { s } = await setup();
    const b = await s.breaches.record({ kind: 'confidentiality', description: 'Public bucket' });
    await expect(s.breaches.close(b.id)).rejects.toMatchObject({ code: 'BREACH_STATE' });
    await expect(s.breaches.close('nope')).rejects.toMatchObject({ code: 'NOT_FOUND' });
    await s.breaches.markReported(b.id, { cause: 'Misconfigured ACL' });
    await expect(s.breaches.extend(b.id, new Date('2027-07-01T00:00:00Z'))).rejects.toMatchObject({ code: 'BREACH_STATE' });
    expect((await s.breaches.close(b.id)).status).toBe('closed');
    await expect(s.breaches.markReported(b.id)).rejects.toMatchObject({ code: 'BREACH_STATE' });
    await expect(s.breaches.markInitialNotice(b.id)).rejects.toMatchObject({ code: 'BREACH_STATE' });
  });

  it('2.22: records who handled a request', async () => {
    const { s } = await setup();
    const r = await s.requests.open(u1, 'grievance', 'otp');
    expect((await s.requests.start(r.id, { by: 'staff:7' })).handled_by).toBe('staff:7');
    expect((await s.requests.complete(r.id, {}, { by: 'staff:9' })).handled_by).toBe('staff:9');
    const r2 = await s.requests.open(u1, 'grievance', 'otp');
    expect((await s.requests.reject(r2.id, 'frivolous', null, { by: 'staff:3' })).handled_by).toBe('staff:3');
  });

  it('2.23: an erasure that has started cannot be rejected', async () => {
    const { s, data } = await setup();
    data.set('1', ['users/1']);
    s.personalData.register('flaky', { principalType: 'user', export: () => [], erase: () => { throw new Error('down'); } });
    const r = await s.requests.open(u1, 'erasure', 'otp');
    await expect(s.requests.complete(r.id)).rejects.toThrow('down');
    await expect(s.requests.reject(r.id, 'frivolous')).rejects.toMatchObject({ code: 'ERASURE_STARTED' });
    expect((await s.principals.state(u1))?.restricted_at).toBeTruthy();
  });

  it('2.24: listeners get typed payloads', async () => {
    const { s } = await setup();
    const seen: string[][] = [];
    s.on('consent.withdrawn', (e) => { seen.push(e.processors); });
    await s.notices.publish(['marketing']);
    await s.consents.grant(u1, 'marketing');
    await s.consents.withdraw(u1, 'marketing');
    expect(seen).toEqual([[]]);
  });

  it('2.25: options objects, and the positional forms still work', async () => {
    const { s, db } = await setup();
    await s.log(u1, 'read', { purpose: 'account', resource: 'orders/1', fields: ['email'], actor: 'staff:1' });
    await s.logs.log(u1, 'read', 'account', 'orders/2', null, 'staff:2');
    const logs = await db.selectFrom('sahmati_processing_logs').select(['resource', 'actor', 'fields']).orderBy('resource').execute();
    expect(logs).toEqual([{ resource: 'orders/1', actor: 'staff:1', fields: '["email"]' }, { resource: 'orders/2', actor: 'staff:2', fields: null }]);
    const a = await s.holds.add(u1, 'legal', { law_ref: 'Tax law', scope: ['orders/1'] });
    const b = await s.holds.add(u1, 'legal', 'Tax law', null, ['orders/1']);
    expect([a.law_ref, a.scope, b.law_ref, b.scope]).toEqual(['Tax law', ['orders/1'], 'Tax law', ['orders/1']]);
    const g1 = await s.principals.addGuardian({ id: 'c' }, { id: 'p' }, { kind: 'parent', method: 'digilocker', verified: true });
    const g2 = await s.principals.addGuardian({ id: 'c' }, { id: 'p' }, 'parent', 'digilocker', true);
    expect([g1.kind, g2.kind, !!g1.verified_at, !!g2.verified_at]).toEqual(['parent', 'parent', true, true]);
  });

  it('2.26: dates are shown to the second, whatever the clock', async () => {
    const s = createSahmati({ db: sqliteDb(), config: config as DeepPartial<SahmatiConfig>, clock: { now: () => new Date('2027-06-01T10:00:00.456Z') } });
    await s.migrate();
    const at: string[] = [];
    s.on('*', (e) => { at.push(e.at); });
    const r = await s.requests.open(u1, 'grievance', 'otp');
    expect([r.created_at, r.due_at, at[0]]).toEqual(['2027-06-01T10:00:00Z', expect.stringMatching(/T10:00:00Z$/), '2027-06-01T10:00:00Z']);
  });
});
