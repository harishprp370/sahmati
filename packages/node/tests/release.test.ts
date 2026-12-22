// Release-readiness review (0.2.1): each test fails on the code before its fix.
import { describe, expect, it } from 'vitest';
import { cleanIp, createSahmati, type SahmatiEvent } from '../src/index.js';
import { Cipher } from '../src/crypto.js';
import { createSchema010 } from './fixtures/schema-0.1.0.js';
import { sqliteDb } from './sqlite.js';

const config = {
  contact: 'Privacy Desk, privacy@example.test',
  urls: { withdraw: 'https://example.test/c', rights: 'https://example.test/r' },
  purposes: {
    marketing: { name: 'Marketing', basis: 'consent' as const, data_items: ['email'], description: 'Offers by email.', retention_days: 30 },
  },
  retention: { inactivity: { enabled: true, period_days: 30, notice_hours: 48 } },
};

async function setup(extra: Record<string, unknown> = {}) {
  let now = new Date('2027-06-01T10:00:00Z');
  const db = sqliteDb();
  const s = createSahmati({ db, config: { ...config, ...extra }, clock: { now: () => now } });
  await s.migrate();
  const events: SahmatiEvent[] = [];
  s.on('*', (e) => void events.push(e));
  return { s, db, events, advanceDays: (d: number) => (now = new Date(now.getTime() + d * 86_400_000)) };
}

describe('release review', () => {
  it('H-4: a deny after a withdrawal does not cancel retention.due', async () => {
    const { s, events, advanceDays } = await setup();
    await s.notices.publish(['marketing']);
    await s.consents.grant({ id: 1 }, 'marketing');
    await s.consents.withdraw({ id: 1 }, 'marketing');
    await s.consents.deny({ id: 1 }, 'marketing', { source: 'banner' });   // "Reject" on the banner later
    advanceDays(31);
    await s.retention.run();
    expect(events.filter((e) => e.event === 'retention.due')).toHaveLength(1);
  });

  it('H-4: a later grant cancels retention.due even when its id and time sort earlier (clock skew)', async () => {
    const { s, db, events, advanceDays } = await setup();
    await s.notices.publish(['marketing']);
    await s.consents.grant({ id: 1 }, 'marketing');
    const withdrawal = (await s.consents.withdraw({ id: 1 }, 'marketing'))!;
    const regrant = await s.consents.grant({ id: 1 }, 'marketing');
    // Server B's clock was behind: its record has a smaller id and an earlier time, but the next seq.
    await db.updateTable('sahmati_consents').set({ id: '00000000000000000000000000', at: '2027-05-01T00:00:00Z' }).where('id', '=', regrant.id).execute();
    expect(Number((await db.selectFrom('sahmati_consents').select('seq').where('id', '=', withdrawal.id).executeTakeFirstOrThrow()).seq)).toBeLessThan(3);
    advanceDays(31);
    await s.retention.run();
    expect(events.filter((e) => e.event === 'retention.due')).toHaveLength(0);
  });

  it('a failing beforeErase hook for one person does not stop inactivity erasure for the next', async () => {
    const { s, advanceDays } = await setup();
    s.personalData.register('records', { export: () => ({}), erase: async () => [] });
    s.personalData.onBeforeErase((ref) => { if (ref.id === '1') throw new Error('hook down'); });
    const errors: unknown[] = [];
    s.events.onError((e) => void errors.push(e));
    await s.principals.touch({ id: 1 });
    await s.principals.touch({ id: 2 });
    advanceDays(28);
    await s.retention.run();   // notices
    advanceDays(2);
    const result = await s.retention.run();
    expect(result.inactivity_erased).toBe(2);
    expect(errors).toHaveLength(1);
  });

  it('R-9: parallel opens never pass max_open', async () => {
    const { s } = await setup({ requests: { max_open: 3 } });
    const results = await Promise.allSettled(Array.from({ length: 8 }, () => s.requests.open({ id: 1 }, 'grievance', 'session')));
    expect(results.filter((r) => r.status === 'fulfilled')).toHaveLength(3);
    expect(results.filter((r) => r.status === 'rejected').map((r) => (r as PromiseRejectedResult).reason.code)).toEqual(Array(5).fill('TOO_MANY_OPEN_REQUESTS'));
  });

  it('AES-GCM: a value with a truncated tag is refused', () => {
    const c = new Cipher('k');
    // An empty plaintext with its real tag cut to 4 bytes: Node accepts that unless authTagLength is fixed.
    const value = c.encrypt('');
    const cut = value.lastIndexOf(':') + 1;
    const raw = Buffer.from(value.slice(cut), 'base64');
    const truncated = value.slice(0, cut) + raw.subarray(0, 16).toString('base64');   // 12-byte IV + 4-byte tag
    expect(c.decrypt(value)).toBe('');
    expect(() => c.decrypt(truncated)).toThrow(/decrypt/i);
  });

  it('migrate(): notices that share a version on an old database get distinct versions', async () => {
    const db = sqliteDb();
    await createSchema010(db);
    const notice = (id: string, at: string) => ({
      id, created_at: at, updated_at: at, purpose_keys: '["marketing"]', version: 1, locale: 'en', body: 'b', data_items: '["email"]',
      withdraw_url: 'w', rights_url: 'r', complaint_info: 'c', contact: 'x', published_at: at,
    });
    await db.insertInto('sahmati_notices').values([notice('01J00000000000000000000001', '2027-01-01T00:00:00Z'), notice('01J00000000000000000000002', '2027-01-01T00:00:01Z')]).execute();
    await createSahmati({ db, config }).migrate();
    const rows = await db.selectFrom('sahmati_notices').select(['id', 'version']).orderBy('id').execute();
    expect(rows.map((r) => Number(r.version))).toEqual([1, 2]);
  });

  it('cleanIp keeps only IP addresses', () => {
    expect(cleanIp('203.0.113.9')).toBe('203.0.113.9');
    expect(cleanIp(' ::ffff:203.0.113.9 ')).toBe('203.0.113.9');
    expect(cleanIp('[2001:db8::1]:443')).toBe('2001:db8::1');
    expect(cleanIp('fe80::1%eth0')).toBe('fe80::1');
    expect(cleanIp('not-an-ip')).toBeNull();
    expect(cleanIp('1.2.3.4'.repeat(30))).toBeNull();
    expect(cleanIp(undefined)).toBeNull();
  });

  it('consent records cut a long source to 32 characters and drop an invalid ip', async () => {
    const { s } = await setup();
    await s.notices.publish(['marketing']);
    const r = await s.consents.grant({ id: 1 }, 'marketing', { source: 'x'.repeat(100), ip: 'evil, 1.2.3.4' });
    expect(r.source).toHaveLength(32);
    expect(r.ip).toBeNull();
  });
});
