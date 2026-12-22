import { createServer, type IncomingMessage } from 'node:http';
import type { AddressInfo } from 'node:net';
import { describe, expect, it } from 'vitest';
import { createSahmati, Processors, type Notifier, type ProcessorNotification, type SahmatiEvent, validateConfig, resolveConfig } from '../src/index.js';
import { sqliteDb } from './sqlite.js';

// Node review 1.3: processor duties (s.6(6), s.8(7)(b)) go through a durable outbox.
type Db = ReturnType<typeof sqliteDb>;

const config = (notify: Record<string, unknown> = { handler: 'tell' }) => ({
  contact: 'Privacy Desk, privacy@example.test',
  urls: { withdraw: 'https://example.test/c', rights: 'https://example.test/r' },
  purposes: {
    marketing: { name: 'Marketing', basis: 'consent' as const, data_items: ['email'], description: 'Offers by email.' },
  },
  processors: {
    mailer: { name: 'Mail provider', purposes: ['marketing'], data_items: ['email'], notify },
    analytics: { name: 'No notify setting', purposes: ['marketing'] },
  },
  retention: { inactivity: { enabled: true, period_days: 30, notice_hours: 48 } },
});

function clock(start = '2028-01-01T00:00:00.000Z') {
  let t = new Date(start).getTime();
  return { now: () => new Date(t), advance: (ms: number) => { t += ms; } };
}

interface Make { db: Db; c: ReturnType<typeof clock>; tell?: Notifier; notify?: Record<string, unknown>; key?: string; rows?: Set<string> }

function make({ db, c, tell = () => {}, notify, key, rows = new Set(['users/1']) }: Make) {
  const s = createSahmati({
    db, config: config(notify), clock: c, encryptionKey: key, notifiers: { tell },
    identify: (ref) => ({ email: rows.has(`users/${ref.id}`) ? `user${ref.id}@example.test` : null }),
  });
  s.personalData.register('db', {
    principalType: 'user',
    export: () => ({}),
    erase: async (_ref, skip) => {
      const out: string[] = [];
      for (const r of [...rows]) if (!(await skip(r))) { rows.delete(r); out.push(r); }
      return out;
    },
  });
  return s;
}

async function withdrawn(s: ReturnType<typeof make>) {
  await s.notices.publish(['marketing']);
  await s.consents.grant({ id: 1 }, 'marketing');
  return s.consents.withdraw({ id: 1 }, 'marketing');
}

const rowsOf = (db: Db) => db.selectFrom('sahmati_processor_notifications').selectAll().orderBy('id').execute();

describe('processor notifications (1.3)', () => {
  it('saves a notification with the withdrawal and sends it after commit; identifiers are dropped once delivered', async () => {
    const db = sqliteDb(); const c = clock(); const got: ProcessorNotification[] = [];
    const s = make({ db, c, tell: (n) => { got.push(n); } });
    await s.migrate();
    const events: SahmatiEvent[] = [];
    s.on('consent.withdrawn', (e) => { events.push(e); });
    await withdrawn(s);
    await s.processors.idle();

    expect(events[0]).toMatchObject({ processors: ['mailer', 'analytics'] });
    expect(got).toHaveLength(1);   // analytics has no notify setting
    expect(got[0]!.payload).toMatchObject({
      event: 'consent.withdrawn', processor: 'mailer', principal: { type: 'user', id: '1' }, purpose: 'marketing',
      instruction: 'stop_processing', identifiers: { email: 'user1@example.test' }, data_items: ['email'],
    });
    const [row] = await rowsOf(db);
    expect(row).toMatchObject({ status: 'delivered', attempts: 1, channel: 'handler', last_error: null });
    expect(JSON.parse(row!.payload).identifiers).toBeUndefined();
  });

  it('a crash between commit and delivery loses nothing: deliverPending() sends it later', async () => {
    const db = sqliteDb(); const c = clock();
    // Process A: the send was claimed and never finished (the process died mid-send).
    const a = make({ db, c, tell: () => new Promise<void>(() => {}) });
    await a.migrate();
    await withdrawn(a);
    // Process B: a second consent whose send never started (died right after commit).
    const b0 = make({ db, c });
    (b0.processors as unknown as { dispatch: () => void }).dispatch = () => {};
    await b0.consents.grant({ id: 2 }, 'marketing');
    await b0.consents.withdraw({ id: 2 }, 'marketing');
    expect((await rowsOf(db)).map((r) => [r.status, r.attempts])).toEqual([['pending', 1], ['pending', 0]]);

    // A new process, on any server.
    const got: string[] = [];
    const b = make({ db, c, tell: (n) => { got.push(n.principal.id); } });
    expect((await b.processors.deliverPending()).delivered).toBe(1);   // A's lease has not run out yet
    c.advance(6 * 60_000);
    expect(await b.checkDeadlines()).toMatchObject({ processors: { delivered: 1, retrying: 0, failed: 0 } });
    expect(got.sort()).toEqual(['1', '2']);
    expect((await rowsOf(db)).map((r) => r.status)).toEqual(['delivered', 'delivered']);
    expect((await b.processors.deliverPending()).delivered).toBe(0);
  });

  it('retries with backoff, records attempts and the last error, then gives up and reports', async () => {
    const db = sqliteDb(); const c = clock();
    const s = make({ db, c, tell: () => { throw new Error('mailer down'); } });
    await s.migrate();
    const failed: SahmatiEvent[] = [];
    s.on('processor.notification_failed', (e) => { failed.push(e); });
    await withdrawn(s);
    await s.processors.idle();

    let [row] = await rowsOf(db);
    expect(row).toMatchObject({ status: 'pending', attempts: 1, last_error: 'mailer down', next_attempt_at: '2028-01-01T00:01:00.000Z' });
    expect((await s.processors.deliverPending()).retrying).toBe(0);   // not due yet
    for (const wait of [60, 300, 900, 3600]) {
      c.advance(wait * 1000);
      expect(await s.processors.deliverPending()).toEqual({ delivered: 0, retrying: 1, failed: 0 });
    }
    c.advance(21600 * 1000);
    expect(await s.processors.deliverPending()).toEqual({ delivered: 0, retrying: 0, failed: 1 });
    [row] = await rowsOf(db);
    expect(row).toMatchObject({ status: 'failed', attempts: 6 });
    expect(failed[0]).toMatchObject({ processor: 'mailer', source_event: 'consent.withdrawn', attempts: 6, error: 'mailer down', principal: { id: '1' } });

    const fixed = make({ db, c });
    expect(await fixed.processors.retryFailed()).toBe(1);
    expect((await fixed.processors.deliverPending()).delivered).toBe(1);
    expect((await fixed.processors.find(row!.id))?.status).toBe('delivered');
  });

  it('two servers running deliverPending() at once send each notification once', async () => {
    const db = sqliteDb(); const c = clock();
    const s = make({ db, c });
    (s.processors as unknown as { dispatch: () => void }).dispatch = () => {};
    await s.migrate();
    await withdrawn(s);
    let calls = 0;
    const tell: Notifier = async () => { calls++; await new Promise((r) => setTimeout(r, 20)); };
    const [x, y] = [make({ db, c, tell }), make({ db, c, tell })];
    const results = await Promise.all([x.processors.deliverPending(), y.processors.deliverPending()]);
    expect(calls).toBe(1);
    expect(results[0].delivered + results[1].delivered).toBe(1);
  });

  it('erasure: identifiers are captured before erasure and survive a failed attempt; the notification is saved with the completion', async () => {
    const db = sqliteDb(); const c = clock(); const got: ProcessorNotification[] = [];
    const rows = new Set(['users/1']);
    const s = make({ db, c, rows, key: 'k', tell: (n) => { got.push(n); } });
    let fail = true;
    s.personalData.register('flaky', { principalType: 'user', export: () => ({}), erase: () => { if (fail) throw new Error('flaky'); return []; } });
    await s.migrate();
    const request = await s.requests.open({ id: 1 }, 'erasure', 'session');
    await expect(s.requests.complete(request.id)).rejects.toThrow('flaky');
    expect(rows.size).toBe(0);              // already erased by the first source
    expect(await rowsOf(db)).toHaveLength(0);   // not complete: nobody told yet
    fail = false;
    await s.requests.complete(request.id);
    await s.processors.idle();
    expect(got[0]!.payload).toMatchObject({ event: 'principal.erased', instruction: 'erase', identifiers: { email: 'user1@example.test' } });
    const [row] = await rowsOf(db);
    expect(row!.payload).toMatch(/^enc:v2:/);   // encrypted at rest
    expect((await s.requests.find(request.id)).progress).not.toHaveProperty('identifiers');
  });

  it('inactivity erasure saves its notifications with the claim', async () => {
    const db = sqliteDb(); const c = clock(); const got: ProcessorNotification[] = [];
    const s = make({ db, c, tell: (n) => { got.push(n); } });
    await s.migrate();
    await s.principals.touch({ id: 1 });
    c.advance(28 * 86_400_000);
    await s.retention.run();   // notice
    c.advance(2 * 86_400_000);
    expect((await s.retention.run()).inactivity_erased).toBe(1);
    await s.processors.idle();
    expect(got.map((n) => [n.processor, n.payload?.identifiers])).toEqual([['mailer', { email: 'user1@example.test' }]]);
  });

  it('webhooks are signed as in the Laravel package; a non-2xx answer is retried', async () => {
    let status = 500;
    const seen: { headers: IncomingMessage['headers']; body: string }[] = [];
    const server = createServer((req, res) => {
      let body = '';
      req.on('data', (d) => { body += d; });
      req.on('end', () => { seen.push({ headers: req.headers, body }); res.statusCode = status; res.end(); });
    });
    await new Promise<void>((r) => server.listen(0, '127.0.0.1', r));
    try {
      const url = `http://127.0.0.1:${(server.address() as AddressInfo).port}/hook`;
      const db = sqliteDb(); const c = clock();
      const s = make({ db, c, notify: { webhook: url, secret: 'shh', headers: { 'X-Team': 'privacy' } } });
      await s.migrate();
      await withdrawn(s);
      await s.processors.idle();
      expect((await rowsOf(db))[0]).toMatchObject({ status: 'pending', channel: 'webhook', last_error: 'Webhook returned HTTP 500.' });
      status = 204;
      c.advance(60_000);
      expect((await s.processors.deliverPending()).delivered).toBe(1);

      const { headers, body } = seen[1]!;
      const payload = JSON.parse(body);
      expect(payload).toMatchObject({ event: 'consent.withdrawn', purpose: 'marketing', delivery_id: headers['x-sahmati-delivery'] });
      expect(headers['x-sahmati-event']).toBe('consent.withdrawn');
      expect(headers['x-team']).toBe('privacy');
      expect(headers['x-sahmati-timestamp']).toBe(String(Math.floor(c.now().getTime() / 1000)));
      expect(headers['x-sahmati-signature']).toBe(Processors.signature('shh', headers['x-sahmati-timestamp'] as string, body));
      // Same algorithm as the PHP: 'sha256='.hash_hmac('sha256', '1.{}', 'k')
      expect(Processors.signature('k', '1', '{}')).toBe('sha256=3dd49b2593d0f9a349e9e71c4bde3e2b862c2be4003fe9b4ba81332029310158');
    } finally {
      server.close();
    }
  });

  it('validates notify settings', () => {
    const errors = (notify: unknown) => validateConfig(resolveConfig({ ...config(), processors: { p: { name: 'P', notify } } } as never));
    expect(errors({ handler: 'x' })).toEqual([]);
    expect(errors({ webhook: 'https://p.example/h', secret: 's' })).toEqual([]);
    expect(errors({ webhook: 'http://localhost:9000/h', secret: 's' })).toEqual([]);
    expect(errors({})).toEqual(['processors.p.notify needs exactly one of webhook or handler.']);
    expect(errors({ webhook: 'ftp://x' })).toEqual(['processors.p.notify.webhook must be an https:// URL (it carries personal data).']);
    expect(errors({ webhook: 'http://p.example/h', secret: 's' })).toEqual(['processors.p.notify.webhook must be an https:// URL (it carries personal data).']);
    expect(errors({ webhook: 'https://p.example/h' })).toEqual(['processors.p.notify.secret is required: unsigned webhooks can be forged.']);
  });
});
