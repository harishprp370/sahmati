import { isIP } from 'node:net';
import { sql } from 'kysely';
import { type Context, type Db, isDuplicate, stamps } from './context.js';
import { ErrorCode, SahmatiError } from './errors.js';
import type { Holds } from './holds.js';
import type { Notices } from './notices.js';
import type { Principals } from './principals.js';
import type { Processors } from './processors.js';
import type { Purposes } from './purposes.js';
import { type Consent, consent as toConsent } from './records.js';
import { iso, type PrincipalLike, type PrincipalRef, principalColumns, principalRef } from './support.js';

const CACHE_MAX = 10_000;

export type ConsentState = 'granted' | 'denied' | 'withdrawn' | 'none';

export interface ConsentOptions {
  actor?: 'self' | 'guardian' | 'nominee';
  actor_ref?: string | null;
  notice_id?: string | null;
  source?: string | null;
  ip?: string | null;
  user_agent?: string | null;
}

/** Append-only consent ledger (s.6; C-1 … C-9). */
export class Consents {
  private cache = new Map<string, { value: boolean; expires: number }>();
  private locks = new Map<string, Promise<unknown>>();

  constructor(
    private ctx: Context,
    private purposes: Purposes,
    private notices: Notices,
    private principals: Principals,
    private holds: Holds,
    private processors: Processors,
  ) {}

  /** Record consent, linked to the notice shown (C-1, C-2, C-6, C-7, C-8). */
  async grant(p: PrincipalLike, purpose: string, options: ConsentOptions = {}): Promise<Consent> {
    const ref = principalRef(p);
    await this.checkGrant(ref, purpose, options);
    const record = await this.append(ref, purpose, 'grant', options);
    this.emit('consent.granted', ref, { purpose, notice_id: record.notice_id, actor: record.actor, record_id: record.id });
    return record;
  }

  /**
   * Record a whole set of choices (a banner or a settings form): purposes set to true are granted,
   * the others denied (a deny after a grant is a withdrawal, C-10). Every check runs before anything
   * is written, and the records are saved in one transaction, so an error leaves none of them
   * (review 2.18). `notice_ids` gives the notice shown for each purpose.
   */
  async recordChoices(p: PrincipalLike, choices: Record<string, boolean>, options: ConsentOptions & { notice_ids?: Record<string, string | null | undefined> } = {}): Promise<Consent[]> {
    const ref = principalRef(p);
    const { notice_ids: noticeIds = {}, ...base } = options;
    const keys = Object.keys(choices);
    for (const key of keys) {
      if (choices[key]) await this.checkGrant(ref, key, { ...base, notice_id: noticeIds[key] ?? null });
      else this.assertConsentBased(key);
    }
    for (let attempt = 0; ; attempt++) {
      type Planned = { purpose: string; event: 'consent.granted' | 'consent.denied' | 'consent.withdrawn'; row: Awaited<ReturnType<Consents['row']>>; processors: string[] };
      const plan: Planned[] = [];
      for (const key of keys) {
        const latest = await this.latest(ref, key);
        if (choices[key]) {
          plan.push({ purpose: key, event: 'consent.granted', row: await this.row(ref, key, 'grant', { ...base, notice_id: noticeIds[key] ?? null }, latest), processors: [] });
        } else if (latest?.action === 'grant') {
          plan.push({ purpose: key, event: 'consent.withdrawn', row: await this.row(ref, key, 'withdraw', { ...base, notice_id: latest.notice_id }, latest), processors: this.purposes.processorsFor(key) });
        } else {
          plan.push({ purpose: key, event: 'consent.denied', row: await this.row(ref, key, 'deny', { ...base, notice_id: null }, latest), processors: [] });
        }
      }
      const withdrawing = [...new Set(plan.flatMap((x) => x.processors))];
      const identifiers = withdrawing.length ? await this.processors.capture(ref, withdrawing) : {};
      let notifications: string[];
      try {
        notifications = await this.ctx.db.transaction().execute(async (trx) => {
          const out: string[] = [];
          for (const x of plan) {
            await trx.insertInto('consents').values(x.row).execute();
            if (x.event === 'consent.withdrawn') {
              out.push(...await this.processors.record(trx, ref, x.processors, 'consent.withdrawn', { purpose: x.purpose, instruction: 'stop_processing' }, identifiers));
            }
          }
          return out;
        });
      } catch (error) {
        if (isDuplicate(error) && attempt < 4) continue;   // another write took a seq: plan again
        throw error;
      }
      for (const key of keys) this.cache.delete(`${ref.type}|${ref.id}|${key}`);
      this.processors.dispatch(notifications);
      return plan.map((x) => {
        const record = toConsent(x.row);
        if (x.event === 'consent.granted') this.emit(x.event, ref, { purpose: x.purpose, notice_id: record.notice_id, actor: record.actor, record_id: record.id });
        else if (x.event === 'consent.withdrawn') this.emit(x.event, ref, { purpose: x.purpose, processors: x.processors, record_id: record.id });
        else this.emit(x.event, ref, { purpose: x.purpose, notice_id: record.notice_id, record_id: record.id });
        return record;
      });
    }
  }

  /** C-6, C-7, C-8 and C-2 checks for a grant, without writing anything. */
  private async checkGrant(ref: PrincipalRef, purpose: string, options: ConsentOptions): Promise<void> {
    this.assertConsentBased(purpose);
    if (await this.principals.isChild(ref)) {
      if (this.purposes.blockedForChildren(purpose)) {
        throw new SahmatiError(ErrorCode.CHILD_BLOCKED_PURPOSE,
          `Purpose '${purpose}' (tracking, monitoring or targeted ads) is not allowed for children (s.9(3)).`);
      }
      const exempt = this.purposes.isChildExempt(purpose);
      const guardianOk = (options.actor ?? 'self') === 'guardian'
        && (await this.principals.verifiedGuardian(ref, options.actor_ref)) !== null;
      if (!exempt && !guardianOk) {
        throw new SahmatiError(ErrorCode.CHILD_NEEDS_GUARDIAN,
          'Consent for a child must come from a verified parent or guardian (s.9(1), Rule 10).');
      }
    }
    await this.grantNotice(purpose, options.notice_id ?? null);
  }

  /** Record that consent was refused. */
  async deny(p: PrincipalLike, purpose: string, options: ConsentOptions = {}): Promise<Consent> {
    const ref = principalRef(p);
    this.assertConsentBased(purpose);
    // C-10: saying no after saying yes is a withdrawal, so processors are told (s.6(6)).
    if ((await this.latest(ref, purpose))?.action === 'grant') {
      const withdrawn = await this.withdraw(ref, purpose, options);
      if (withdrawn) return withdrawn;
    }
    const record = await this.append(ref, purpose, 'deny', options);
    this.emit('consent.denied', ref, { purpose, notice_id: record.notice_id, record_id: record.id });
    return record;
  }

  /**
   * Withdraw (C-5, C-9). Returns null when nothing was granted. The record takes the next `seq`
   * after the grant it withdraws, which is unique: of two withdrawals at once, on any number of
   * servers, one is saved and the other finds the purpose already withdrawn (review 2.14).
   */
  async withdraw(p: PrincipalLike, purpose: string, options: ConsentOptions = {}): Promise<Consent | null> {
    const ref = principalRef(p);
    return this.serialise(`${ref.type}|${ref.id}|${purpose}`, async () => {
      const processors = this.purposes.processorsFor(purpose);
      let identifiers: Record<string, Record<string, unknown>> | null = null;
      for (let attempt = 0; ; attempt++) {
        const latest = await this.latest(ref, purpose);
        if (latest?.action !== 'grant') return null;
        identifiers ??= await this.processors.capture(ref, processors);
        // The withdrawal and the processor notifications (PN-1) are saved together: if the process
        // stops after commit, deliverPending() still tells the processors (s.6(6)).
        const row = await this.row(ref, purpose, 'withdraw', { ...options, notice_id: latest.notice_id }, latest);
        let notifications: string[];
        try {
          notifications = await this.ctx.db.transaction().execute(async (trx) => {
            await trx.insertInto('consents').values(row).execute();
            return this.processors.record(trx, ref, processors, 'consent.withdrawn', { purpose, instruction: 'stop_processing' }, identifiers!);
          });
        } catch (error) {
          if (isDuplicate(error) && attempt < 4) continue;   // another record took this seq: look again
          throw error;
        }
        this.cache.delete(`${ref.type}|${ref.id}|${purpose}`);
        this.processors.dispatch(notifications);
        const record = toConsent(row);
        this.emit('consent.withdrawn', ref, { purpose, processors, record_id: record.id });
        return record;
      }
    });
  }

  /** granted | denied | withdrawn | none (C-3). */
  async state(p: PrincipalLike, purpose: string, db: Db = this.ctx.db): Promise<ConsentState> {
    const action = (await this.latest(principalRef(p), purpose, db))?.action;
    return action === 'grant' ? 'granted' : action === 'deny' ? 'denied' : action === 'withdraw' ? 'withdrawn' : 'none';
  }

  /** May this purpose be used for this person now? (C-4, C-8, R-2, G-3). Unknown purposes: false. */
  async has(p: PrincipalLike, purpose: string): Promise<boolean> {
    const ref = principalRef(p);
    if (!this.purposes.exists(purpose)) return false;
    const key = `${ref.type}|${ref.id}|${purpose}`;
    const mode = this.ctx.config.consent.on_failure;
    try {
      const value = await this.evaluate(ref, purpose);
      if (mode === 'cache') this.remember(key, value);
      return value;
    } catch (error) {
      this.ctx.events.reportError(error);   // never silent: a database outage must show up (review 2.11)
      if (mode === 'open') return true;
      if (mode === 'cache') {
        const hit = this.cache.get(key);
        return Boolean(hit && hit.expires > Date.now() && hit.value);
      }
      return false; // closed (default)
    }
  }

  /**
   * The on_failure: 'cache' fallback. Bounded: expired entries are dropped first, then the oldest,
   * so it never grows past CACHE_MAX entries however many people the process sees.
   */
  private remember(key: string, value: boolean): void {
    const now = Date.now();
    this.cache.delete(key);   // re-insert at the end (Map keeps insertion order)
    this.cache.set(key, { value, expires: now + this.ctx.config.consent.cache_ttl_seconds * 1000 });
    if (this.cache.size <= CACHE_MAX) return;
    for (const [k, v] of this.cache) if (v.expires <= now) this.cache.delete(k);
    for (const k of this.cache.keys()) {
      if (this.cache.size <= CACHE_MAX) break;
      this.cache.delete(k);
    }
  }

  /** Every record for one person, oldest first (s.6(10) proof). With `limit`, only the newest that many. */
  async history(p: PrincipalLike, purpose?: string, db: Db = this.ctx.db, limit?: number): Promise<Consent[]> {
    const ref = principalRef(p);
    let q = db.selectFrom('consents').selectAll().where('principal_type', '=', ref.type).where('principal_id', '=', ref.id);
    if (purpose) q = q.where('purpose_key', '=', purpose);
    if (limit) {
      const newest = await q.orderBy('at', 'desc').orderBy(sql`coalesce(seq, 0)`, 'desc').orderBy('id', 'desc').limit(limit).execute();
      return newest.reverse().map(toConsent);
    }
    return (await q.orderBy('at').orderBy(sql`coalesce(seq, 0)`).orderBy('id').execute()).map(toConsent);
  }

  private async evaluate(ref: PrincipalRef, purpose: string): Promise<boolean> {
    const state = await this.principals.state(ref);
    if (state?.restricted_at && !(await this.holds.coversPurpose(ref, purpose))) return false; // R-2
    if (state?.is_child && this.purposes.blockedForChildren(purpose)) return false; // C-8
    if (this.purposes.get(purpose).basis === 'legitimate_use') return true; // C-4
    return (await this.latest(ref, purpose))?.action === 'grant';
  }

  private async latest(ref: PrincipalRef, purpose: string, db: Db = this.ctx.db): Promise<Consent | null> {
    const row = await db.selectFrom('consents').selectAll()
      .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id).where('purpose_key', '=', purpose)
      .orderBy(sql`coalesce(seq, 0)`, 'desc').orderBy('at', 'desc').orderBy('id', 'desc').limit(1).executeTakeFirst();
    return row ? toConsent(row) : null;
  }

  private assertConsentBased(purpose: string): void {
    if (!this.purposes.isConsentBased(purpose)) {
      throw new SahmatiError(ErrorCode.NOT_CONSENT_BASED,
        `Purpose '${purpose}' uses a legitimate use (s.7), so there is no consent to record (C-6).`);
    }
  }

  /** Append with the next `seq`; if another record takes it first, read the latest again and retry. */
  private async append(ref: PrincipalRef, purpose: string, action: 'grant' | 'deny' | 'withdraw', options: ConsentOptions): Promise<Consent> {
    for (let attempt = 0; ; attempt++) {
      const row = await this.row(ref, purpose, action, options, await this.latest(ref, purpose));
      try {
        await this.ctx.db.insertInto('consents').values(row).execute();
      } catch (error) {
        if (isDuplicate(error) && attempt < 4) continue;
        throw error;
      }
      this.cache.delete(`${ref.type}|${ref.id}|${purpose}`);
      return toConsent(row);
    }
  }

  private async row(ref: PrincipalRef, purpose: string, action: 'grant' | 'deny' | 'withdraw', options: ConsentOptions, latest: Consent | null) {
    let noticeId = options.notice_id ?? null;
    if (action === 'grant') {
      noticeId = await this.grantNotice(purpose, noticeId);
    } else if (!noticeId) {
      noticeId = (await this.notices.current(purpose))?.id ?? null;
    }

    const s = stamps(this.ctx);
    const row = {
      ...s, ...principalColumns(ref), purpose_key: purpose, notice_id: noticeId, action,
      actor: options.actor ?? 'self', actor_ref: options.actor_ref ?? null, source: options.source ? String(options.source).slice(0, 32) : null,
      ip: cleanIp(options.ip), user_agent: options.user_agent ? options.user_agent.slice(0, 255) : null, at: s.created_at,
      seq: (latest?.seq ?? 0) + 1,
    };
    return row;
  }

  /** The notice a grant cites (C-2): the one given, if published and covering the purpose, else the current one. */
  private async grantNotice(purpose: string, noticeId: string | null): Promise<string> {
    const notice = noticeId ? await this.notices.find(noticeId) : await this.notices.current(purpose);
    if (!notice || !notice.purpose_keys.includes(purpose)) {
      throw new SahmatiError(ErrorCode.NO_PUBLISHED_NOTICE,
        `No published notice covers '${purpose}'. Publish one before asking for consent (C-2).`);
    }
    return notice.id;
  }

  private emit(event: 'consent.granted' | 'consent.denied' | 'consent.withdrawn', principal: PrincipalRef, extra: Record<string, unknown>) {
    this.ctx.events.emit({ event, at: iso(this.ctx.clock.now()), principal, ...extra });
  }

  /** In-process lock so a double click can't withdraw twice. */
  private async serialise<T>(key: string, fn: () => Promise<T>): Promise<T> {
    const prev = this.locks.get(key) ?? Promise.resolve();
    const run = prev.catch(() => undefined).then(fn);
    this.locks.set(key, run);
    try {
      return await run;
    } finally {
      if (this.locks.get(key) === run) this.locks.delete(key);
    }
  }
}

/** Keeps an IP address only if it is one (v4 or v6, brackets and zone removed); a header value can be anything. */
export function cleanIp(value: unknown): string | null {
  if (typeof value !== 'string') return null;
  let v = value.trim();
  if (v.startsWith('::ffff:') && isIP(v.slice(7)) === 4) v = v.slice(7);
  v = v.replace(/^\[(.*)\](:\d+)?$/, '$1').replace(/%.*$/, '');
  return isIP(v) ? v.slice(0, 64) : null;
}
