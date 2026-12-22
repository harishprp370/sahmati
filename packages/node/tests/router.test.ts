import type { AddressInfo } from 'node:net';
import express from 'express';
import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import { createSahmati, type Sahmati } from '../src/index.js';
import { sahmatiRouter } from '../src/express.js';
import { sqliteDb } from './sqlite.js';

const config = {
  contact: 'Privacy Desk, privacy@example.test',
  urls: { withdraw: 'https://example.test/c', rights: 'https://example.test/r' },
  purposes: {
    account: { name: 'Account', description: 'Test purpose.', basis: 'legitimate_use' as const, legitimate_use: 'voluntary' as const, data_items: ['email'] },
    marketing: { name: 'Marketing', basis: 'consent' as const, data_items: ['email'], description: 'Offers by email.' },
    analytics: { name: 'Analytics', basis: 'consent' as const, data_items: ['device'], description: 'Usage stats.' },
  },
};

let s: Sahmati;
let base: string;
let server: ReturnType<ReturnType<typeof express>['listen']>;

beforeAll(async () => {
  s = createSahmati({ db: sqliteDb(), config, encryptionKey: 'k' });
  await s.migrate();
  await s.notices.publish(['marketing']);
  await s.notices.publish(['analytics']);
  s.personalData.register('profile', { export: (ref) => ({ email: `u${ref.id}@example.test` }) });
  const app = express();
  // Fake login: "x-user" header. Real apps use sessions or tokens.
  app.use((req, _res, next) => {
    const id = req.get('x-user');
    if (id) (req as any).user = { id, type: req.get('x-user-type') ?? 'customer' };   // an app's own user "type" field
    next();
  });
  app.use('/api/privacy', sahmatiRouter(s, { bannerPurposes: ['analytics'], consentPurposes: ['marketing'] }));
  await new Promise<void>((r) => (server = app.listen(0, '127.0.0.1', () => r())));
  base = `http://127.0.0.1:${(server.address() as AddressInfo).port}/api/privacy`;
});
afterAll(() => server?.close());

const call = (path: string, init: { method?: string; body?: unknown; user?: string; cookie?: string; type?: string; userType?: string } = {}) =>
  fetch(base + path, {
    method: init.method ?? 'GET',
    headers: {
      ...(init.body !== undefined ? { 'content-type': init.type ?? 'application/json' } : {}),
      ...(init.user ? { 'x-user': init.user } : {}),
      ...(init.userType ? { 'x-user-type': init.userType } : {}),
      ...(init.cookie ? { cookie: init.cookie } : {}),
    },
    body: init.body === undefined ? undefined : typeof init.body === 'string' ? init.body : JSON.stringify(init.body),
  });

describe('sahmatiRouter (spec/http.md)', () => {
  it('2.8: identifies a user by id only, so a user "type" field never changes who they are', async () => {
    await call('/consents/marketing', { method: 'POST', body: { action: 'grant' }, user: '70', userType: 'customer' });
    const o = await (await call('/', { user: '70', userType: 'premium' })).json() as any;
    expect(o.principal).toEqual({ type: 'user', id: '70' });
    expect(o.consents[0].state).toBe('granted');
  });

  it('2.9: records the notice the person was shown', async () => {
    const shown = await s.notices.current('marketing');
    await s.notices.publish(['marketing']);   // a newer version appears meanwhile
    await call('/consents/marketing', { method: 'POST', body: { action: 'grant', notice_id: shown!.id }, user: '71' });
    expect((await s.consents.history({ type: 'user', id: '71' }))[0]!.notice_id).toBe(shown!.id);
    expect((await call('/consents/marketing', { method: 'POST', body: { action: 'grant', notice_id: 'x' }, user: '71' })).status).toBe(422);
    const other = await s.notices.current('analytics');
    const wrong = await call('/consents/marketing', { method: 'POST', body: { action: 'grant', notice_id: other!.id }, user: '71' });
    expect(wrong.status).toBe(422);
    expect(await wrong.json()).toMatchObject({ error: 'NO_PUBLISHED_NOTICE' });
    const banner = await (await call('/banner', { method: 'POST', body: { choice: 'accept', notice_ids: { analytics: other!.id } } })).json() as any;
    expect(banner.purposes[0]).toMatchObject({ state: 'granted' });
  });

  it('requires sign-in for the overview', async () => {
    expect((await call('/')).status).toBe(401);
    const o = await (await call('/', { user: '1' })).json() as any;
    expect(o.consents.map((c: any) => c.purpose)).toEqual(['marketing']);
    expect(o.request_types).toContain('access');
    expect(o.contact).toBe(config.contact);
  });

  it('grants and withdraws consent; refuses purposes not offered', async () => {
    let o = await (await call('/consents/marketing', { method: 'POST', body: { action: 'grant' }, user: '2' })).json() as any;
    expect(o.consents[0]).toMatchObject({ state: 'granted', allowed: true });
    o = await (await call('/consents/marketing', { method: 'POST', body: { action: 'withdraw' }, user: '2' })).json() as any;
    expect(o.consents[0].state).toBe('withdrawn');
    expect((await call('/consents/account', { method: 'POST', body: { action: 'grant' }, user: '2' })).status).toBe(404);
    expect((await call('/consents/marketing', { method: 'POST', body: { action: 'maybe' }, user: '2' })).status).toBe(422);
    const history = await (await call('/history', { user: '2' })).json() as any;
    expect(history.map((h: any) => h.action)).toEqual(['grant', 'withdraw']);
  });

  it('rejects form posts (CSRF): JSON only', async () => {
    const res = await call('/consents/marketing', { method: 'POST', body: 'action=grant', type: 'application/x-www-form-urlencoded', user: '2' });
    expect(res.status).toBe(415);
  });

  it('gives guests a visitor cookie and records banner choices', async () => {
    const first = await call('/banner');
    const cookie = first.headers.get('set-cookie')!;
    expect(cookie).toMatch(/sahmati_visitor=[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12};/);   // random UUID (2.17)
    expect(cookie).toMatch(/HttpOnly/i);
    expect(await first.json() as any).toMatchObject({ decided: false, purposes: [{ purpose: 'analytics', state: 'none' }] });

    const jar = cookie.split(';')[0]!;
    const saved = await (await call('/banner', { method: 'POST', body: { choice: 'custom', purposes: ['analytics', 'marketing'] }, cookie: jar })).json() as any;
    expect(saved).toMatchObject({ decided: true, purposes: [{ state: 'granted' }] });
    const after = await (await call('/banner', { cookie: jar })).json() as any;
    expect(after.decided).toBe(true);
    expect(await s.has({ type: 'visitor', id: jar.split('=')[1]! }, 'analytics')).toBe(true);
    expect(await s.has({ type: 'visitor', id: jar.split('=')[1]! }, 'marketing')).toBe(false); // not a banner purpose

    const rejected = await (await call('/banner', { method: 'POST', body: { choice: 'reject' }, cookie: jar })).json() as any;
    expect(rejected.purposes[0].state).toBe('withdrawn'); // C-10
  });

  it('2.17: ignores old ULID visitor cookies and marks the cookie Secure behind an HTTPS proxy', async () => {
    const res = await fetch(base + '/banner', { headers: { cookie: 'sahmati_visitor=01jfwz0000000000000000000a', 'x-forwarded-proto': 'https' } });
    const cookie = res.headers.get('set-cookie')!;
    expect(cookie).toMatch(/sahmati_visitor=[0-9a-f-]{36};/);
    expect(cookie).toMatch(/Secure/);
  });

  it('2.18: banner choices are all or nothing', async () => {
    const jar = (await call('/banner')).headers.get('set-cookie')!.split(';')[0]!;
    const id = jar.split('=')[1]!;
    await s.principals.markChild({ type: 'visitor', id });   // a grant now fails (no guardian)
    const res = await call('/banner', { method: 'POST', body: { choice: 'accept' }, cookie: jar });
    expect(res.status).toBe(422);
    expect(await s.consents.history({ type: 'visitor', id })).toEqual([]);
  });

  it('answers access at once, downloadable only by the owner', async () => {
    const res = await call('/requests', { method: 'POST', body: { type: 'access' }, user: '3' });
    expect(res.status).toBe(201);
    const r = await res.json() as any;
    expect(r).toMatchObject({ type: 'access', status: 'completed', downloadable: true });
    const full = await (await call(`/requests/${r.id}`, { user: '3' })).json() as any;
    expect(full.response.export.personal_data.profile.email).toBe('u3@example.test');
    expect((await call(`/requests/${r.id}`, { user: '4' })).status).toBe(404);
  });

  it('validates nominations and unknown types', async () => {
    expect((await call('/requests', { method: 'POST', body: { type: 'nomination' }, user: '5' })).status).toBe(422);
    expect((await call('/requests', { method: 'POST', body: { type: 'teleport' }, user: '5' })).status).toBe(422);
    const ok = await call('/requests', { method: 'POST', body: { type: 'erasure', message: 'Please delete' }, user: '5' });
    expect(await ok.json() as any).toMatchObject({ type: 'erasure', status: 'open', downloadable: false });
    const o = await (await call('/', { user: '5' })).json() as any;
    expect(o.restricted).toBe(true);
  });

  it('serves the public notice; 404 for unknown purposes', async () => {
    const n = await (await call('/notice/marketing')).json() as any;
    expect(n.body).toContain('Offers by email.');
    expect((await call('/notice/nope')).status).toBe(404);
  });

  it('rate-limits request creation', async () => {
    let last = 0;
    for (let i = 0; i < 11; i++) last = (await call('/requests', { method: 'POST', body: { type: 'grievance' }, user: '6' })).status;
    expect(last).toBe(429);
  });
});

describe('caching', () => {
  it('marks every answer no-store, errors included', async () => {
    for (const path of ['/', '/banner', '/notice/marketing']) expect((await call(path)).headers.get('cache-control')).toBe('no-store');
  });
});
