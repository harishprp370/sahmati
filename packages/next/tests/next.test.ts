import { beforeAll, describe, expect, it } from 'vitest';
import { createSahmati, type Sahmati } from '@sahmati/node';
import { clientIp, createRouteHandlers, hasConsent, sahmatiSingleton, trackActivity, withConsent } from '../src/index.js';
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
let GET: ReturnType<typeof createRouteHandlers>['GET'];
let POST: ReturnType<typeof createRouteHandlers>['POST'];

// Fake auth: an "x-user" header. A real app reads its session (Auth.js, Clerk, iron-session...).
const principal = (req: Request) => {
  const id = req.headers.get('x-user');
  return id ? { type: 'user', id } : null;
};

beforeAll(async () => {
  s = createSahmati({ db: sqliteDb(), config, encryptionKey: 'k' });
  await s.migrate();
  await s.notices.publish(['marketing']);
  await s.notices.publish(['analytics']);
  s.personalData.register('profile', { export: (ref) => ({ email: `u${ref.id}@example.test` }) });
  ({ GET, POST } = createRouteHandlers(s, { principal, bannerPurposes: ['analytics'], consentPurposes: ['marketing'] }));
});

/** Call the handlers the way Next does for app/api/privacy/[[...sahmati]]/route.ts. */
const call = (path: string, init: { method?: string; body?: unknown; user?: string; cookie?: string; type?: string; headers?: Record<string, string>; ctx?: boolean } = {}) => {
  const method = init.method ?? 'GET';
  const req = new Request('https://shop.example/api/privacy' + path, {
    method,
    headers: {
      ...(init.body !== undefined ? { 'content-type': init.type ?? 'application/json' } : {}),
      ...(init.user ? { 'x-user': init.user } : {}),
      ...(init.cookie ? { cookie: init.cookie } : {}),
      ...init.headers,
    },
    body: init.body === undefined ? undefined : typeof init.body === 'string' ? init.body : JSON.stringify(init.body),
  });
  const segments = path.split('?')[0]!.split('/').filter(Boolean);
  const ctx = init.ctx === false ? undefined : { params: Promise.resolve({ sahmati: segments.length ? segments : undefined }) };
  return (method === 'POST' ? POST : GET)(req, ctx);
};

describe('createRouteHandlers (spec/http.md)', () => {
  it('answers 401 to a guest on the overview, and never lets it be cached', async () => {
    const res = await call('/');
    expect(res.status).toBe(401);
    expect(res.headers.get('cache-control')).toBe('no-store');
  });

  it('grants and withdraws through the API, citing the notice the person was shown', async () => {
    const o = await (await call('/', { user: '1' })).json() as any;
    const noticeId = o.consents[0].notice_id;
    expect(o.consents[0]).toMatchObject({ purpose: 'marketing', state: 'none' });

    const granted = await (await call('/consents/marketing', { method: 'POST', user: '1', body: { action: 'grant', notice_id: noticeId } })).json() as any;
    expect(granted.consents[0]).toMatchObject({ state: 'granted', allowed: true });
    expect(await hasConsent(s, { type: 'user', id: '1' }, 'marketing')).toBe(true);

    await call('/consents/marketing', { method: 'POST', user: '1', body: { action: 'withdraw' } });
    expect(await hasConsent(s, { type: 'user', id: '1' }, 'marketing')).toBe(false);
    const history = await (await call('/history', { user: '1' })).json() as any[];
    expect(history.map((h) => h.action)).toEqual(['grant', 'withdraw']);
  });

  it('gives a guest a random visitor cookie and remembers the banner choice', async () => {
    const first = await call('/banner');
    expect(first.status).toBe(200);
    const setCookie = first.headers.get('set-cookie')!;
    expect(setCookie).toMatch(/^sahmati_visitor=[0-9a-f-]{36}; Max-Age=31536000; Path=\/; HttpOnly; SameSite=Lax; Secure$/);
    const cookie = setCookie.split(';')[0]!;

    const saved = await (await call('/banner', { method: 'POST', cookie, body: { choice: 'accept' } })).json() as any;
    expect(saved.decided).toBe(true);
    const again = await call('/banner', { cookie });
    expect(again.headers.get('set-cookie')).toBeNull();
    expect((await again.json() as any).purposes[0].state).toBe('granted');
  });

  it('opens an access request and returns the export to its owner only', async () => {
    const created = await call('/requests', { method: 'POST', user: '2', body: { type: 'access' } });
    expect(created.status).toBe(201);
    const { id, downloadable } = await created.json() as any;
    expect(downloadable).toBe(true);
    const own = await (await call(`/requests/${id}`, { user: '2' })).json() as any;
    expect(own.response.export.personal_data.profile.email).toBe('u2@example.test');
    expect((await call(`/requests/${id}`, { user: '3' })).status).toBe(404);
  });

  it('works without route params, from the URL and basePath', async () => {
    const res = await call('/notice/marketing', { ctx: false });
    expect(res.status).toBe(200);
    expect((await res.json() as any).purpose_keys).toEqual(['marketing']);
  });

  it('refuses non-JSON, bad JSON and oversized bodies', async () => {
    expect((await call('/banner', { method: 'POST', body: 'choice=accept', type: 'application/x-www-form-urlencoded' })).status).toBe(415);
    expect((await call('/banner', { method: 'POST', body: '{nope' })).status).toBe(400);
    expect((await call('/banner', { method: 'POST', body: JSON.stringify({ choice: 'accept', pad: 'x'.repeat(20_000) }) })).status).toBe(413);
  });

  it('answers 404 for unknown paths and 422 with the error code for refused actions', async () => {
    expect((await call('/nope', { user: '1' })).status).toBe(404);
    const bad = await call('/requests', { method: 'POST', user: '1', body: { type: 'teleport' } });
    expect(bad.status).toBe(422);
    expect((await bad.json() as any).error).toBe('VALIDATION');
  });

  it('rate-limits guests by the address their proxy saw, not one the client sent', async () => {
    const { GET: limitedGet } = createRouteHandlers(s, { principal, bannerPurposes: ['analytics'], rateLimit: { reads: 2 } });
    // The client sends any X-Forwarded-For it likes; the proxy appends the real address on the right.
    const hit = (forged: string, real: string) => limitedGet(new Request('https://shop.example/api/privacy/banner', { headers: { 'x-forwarded-for': `${forged}, ${real}` } }),
      { params: Promise.resolve({ sahmati: ['banner'] }) });
    expect((await hit('1.1.1.1', '203.0.113.5')).status).toBe(200);
    expect((await hit('2.2.2.2', '203.0.113.5')).status).toBe(200);
    expect((await hit('3.3.3.3', '203.0.113.5')).status).toBe(429);   // a new forged entry doesn't help
    expect((await hit('3.3.3.3', '203.0.113.6')).status).toBe(200);
  });

  it('reads the client address per trustedProxies or clientIp, and only keeps valid IPs', () => {
    const req = (xff: string) => new Request('https://shop.example/', { headers: { 'x-forwarded-for': xff } });
    expect(clientIp(req('9.9.9.9, 203.0.113.5, 10.0.0.1'), 2)).toBe('203.0.113.5');
    expect(clientIp(req('203.0.113.5'), 1)).toBe('203.0.113.5');
    expect(clientIp(req('203.0.113.5'), 0)).toBeNull();
    expect(clientIp(req('<script>, x'.repeat(20)), 1)).toBeNull();
    expect(clientIp(new Request('https://shop.example/', { headers: { 'x-real-ip': '2001:db8::1' } }))).toBe('2001:db8::1');
  });

  it('records the address from clientIp() in the consent ledger', async () => {
    const { POST: post } = createRouteHandlers(s, { principal: () => ({ type: 'user', id: 'ip1' }), consentPurposes: ['marketing'], clientIp: (r) => r.headers.get('cf-connecting-ip') });
    await s.notices.publish(['marketing']);
    const res = await post(new Request('https://shop.example/api/privacy/consents/marketing', {
      method: 'POST', headers: { 'content-type': 'application/json', 'cf-connecting-ip': '198.51.100.7', 'x-forwarded-for': '6.6.6.6' }, body: JSON.stringify({ action: 'grant' }),
    }), { params: Promise.resolve({ sahmati: ['consents', 'marketing'] }) });
    expect(res.status).toBeLessThan(300);
    const [record] = await s.consents.history({ type: 'user', id: 'ip1' });
    expect(record!.ip).toBe('198.51.100.7');
  });

  it('accepts a lazy or promised instance', async () => {
    const { GET: lazyGet } = createRouteHandlers(async () => s, { principal });
    expect((await lazyGet(new Request('https://shop.example/api/privacy/notice/marketing'), { params: Promise.resolve({ sahmati: ['notice', 'marketing'] }) })).status).toBe(200);
  });
});

describe('helpers', () => {
  it('withConsent runs the handler only with consent', async () => {
    const handler = withConsent(s, 'marketing', async () => Response.json({ ok: true }), { principal });
    const denied = await handler(new Request('https://shop.example/newsletter', { headers: { 'x-user': '9' } }), {});
    expect(denied.status).toBe(403);
    expect((await denied.json() as any)).toMatchObject({ error: 'CONSENT_REQUIRED', purpose: 'marketing' });

    await s.consents.grant({ type: 'user', id: '9' }, 'marketing');
    expect((await handler(new Request('https://shop.example/newsletter', { headers: { 'x-user': '9' } }), {})).status).toBe(200);
    expect((await handler(new Request('https://shop.example/newsletter'), {})).status).toBe(403);   // guest
  });

  it('trackActivity writes at most once per window and ignores guests', async () => {
    const p = { type: 'user', id: '40' };
    await trackActivity(s, null);
    await trackActivity(s, p);
    const first = (await s.principals.state(p))?.last_activity_at;
    expect(first).toBeTruthy();
    await trackActivity(s, p);
    expect((await s.principals.state(p))?.last_activity_at).toBe(first);
  });

  it('sahmatiSingleton creates and migrates once, even across reloads', async () => {
    let made = 0;
    const create = () => {
      made++;
      return createSahmati({ db: sqliteDb(), config });
    };
    const a = sahmatiSingleton(create, { key: 'test' });
    const b = sahmatiSingleton(create, { key: 'test' });
    expect(await a).toBe(await b);
    expect(made).toBe(1);
    expect(await (await a).purposes.exists('marketing')).toBe(true);
  });
});
