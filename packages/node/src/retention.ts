import { type Context, insertOnce, stamps } from './context.js';
import { ErrorCode, SahmatiError } from './errors.js';
import type { Holds } from './holds.js';
import type { PersonalData } from './personal-data.js';
import type { Principals } from './principals.js';
import type { Processors } from './processors.js';
import type { Purposes } from './purposes.js';
import type { PrincipalStateTable, SahmatiDatabase } from './db/schema.js';
import type { Requests } from './requests.js';
import { addDays, addHours, iso, type PrincipalRef } from './support.js';
import { type Selectable, sql } from 'kysely';

/**
 * Daily job (H-3, H-4, H-5; s.8(7)–(8), Rule 8). Run with a scheduler, once per day:
 *   await sahmati.retention.run();
 */
export class Retention {
  constructor(private ctx: Context, private principals: Principals, private personalData: PersonalData,
    private holds: Holds, private purposes: Purposes, private processors: Processors, private requests: Requests) {}

  /** Runs every step; one that fails is reported to `events.onError` and counts 0, and the rest still run. */
  async run() {
    const step = async (fn: () => Promise<number>) => {
      try {
        return await fn();
      } catch (error) {
        this.ctx.events.reportError(error);
        return 0;
      }
    };
    return {
      erased: await step(() => this.eraseReleased()),
      retention_due: await step(() => this.purposeRetention()),
      inactivity_notices: await step(() => this.inactivityNotices()),
      inactivity_erased: await step(() => this.inactivityErasure()),
      exports_expired: await step(() => this.requests.expireExports()),
      pruned: await step(() => this.prune()),
    };
  }

  /**
   * Delete Sahmati's own records older than `retention.prune_after_days` (off by default; review
   * 2.5): processing and sharing logs, closed requests other than erasures (the retention job reads
   * those), sent or failed processor notifications, and holds that ended. Consents, notices,
   * markers and erasure records are kept: they are proof, or guard one-time actions.
   */
  async prune(): Promise<number> {
    const days = this.ctx.config.retention.prune_after_days;
    if (days == null) return 0;
    const cutoff = iso(addDays(this.ctx.clock.now(), -Math.max(days, this.ctx.config.retention.log_hold_days)));
    const db = this.ctx.db;
    const batches: [keyof SahmatiDatabase & string, (q: any) => any][] = [
      ['processing_logs', (q) => q.where('at', '<', cutoff)],
      ['sharing_logs', (q) => q.where('at', '<', cutoff)],
      ['data_requests', (q) => q.where('status', 'in', ['completed', 'rejected']).where('type', '!=', 'erasure').where('updated_at', '<', cutoff)],
      ['processor_notifications', (q) => q.where('status', 'in', ['delivered', 'failed']).where('updated_at', '<', cutoff)],
      ['holds', (q) => q.where('until', 'is not', null).where('until', '<', cutoff)],
    ];
    let count = 0;
    for (const [table, filter] of batches) {
      // Select a batch of ids, then delete them: MySQL allows no LIMIT in a DELETE subquery.
      for (;;) {
        const ids = (await filter((db as any).selectFrom(table).select('id')).limit(PAGE).execute()).map((r: { id: string }) => r.id);
        if (ids.length === 0) break;
        await (db as any).deleteFrom(table).where('id', 'in', ids).execute();
        count += ids.length;
        if (ids.length < PAGE) break;
      }
    }
    return count;
  }

  /** H-3: after a completed erasure, erase items whose holds have ended; mark anonymised when none are left. */
  async eraseReleased(): Promise<number> {
    let count = 0;
    let failed = false;
    const nowIso = iso(this.ctx.clock.now());
    const since = await this.lastReleaseRun();
    // Only people with something to do: no active hold left (erase the rest and mark anonymised),
    // or a hold that ended since the last complete run. Everyone else waits for their holds, and
    // is not loaded or passed to the erase handlers every day.
    const hold = (eb: any) => eb.selectFrom('holds').select('holds.id')
      .whereRef('holds.principal_type', '=', 'principal_states.principal_type')
      .whereRef('holds.principal_id', '=', 'principal_states.principal_id');
    const pending = pages((after) => this.ctx.db.selectFrom('principal_states').selectAll()
      .where('restricted_at', 'is not', null).where('anonymised_at', 'is', null)
      .where((eb) => eb.or([
        eb.not(eb.exists(hold(eb).where((h: any) => h.or([h('holds.until', 'is', null), h('holds.until', '>', nowIso)])))),
        eb.exists(hold(eb).where('holds.until', '<=', nowIso).where('holds.until', '>', since)),
      ]))
      .where('id', '>', after).orderBy('id').limit(PAGE).execute());
    for await (const state of pending) {
      const ref = refOf(state);
      const requests = this.ctx.db.selectFrom('data_requests').select('status')
        .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id).where('type', '=', 'erasure');
      const statuses = (await requests.execute()).map((r) => r.status);
      const open = statuses.some((s) => !['completed', 'rejected'].includes(s));
      const completed = statuses.includes('completed');
      if (open || (!completed && !state.inactivity_erased_at)) continue;

      // Erase-once (H-6): only items released since, never repeated. One failing source must not
      // stop the job for everyone; it is retried on the next run.
      let erased: string[];
      try {
        erased = await this.personalData.erase(ref, Number(state.erasure_generation ?? 0));
      } catch (error) {
        this.ctx.events.reportError(error);
        failed = true;   // the window is not moved on, so the next run tries again
        continue;
      }
      if (erased.length) {
        // Processors were told at the first erasure.
        this.ctx.events.emit({ event: 'principal.erased', at: iso(this.ctx.clock.now()), principal: ref, items: erased, processors: [] });
        count++;
      }
      if ((await this.holds.active(ref)).length === 0) await this.principals.set(ref, { anonymised_at: this.ctx.clock.now() });
    }
    if (!failed) await this.setLastReleaseRun(nowIso);
    return count;
  }

  /** End of the last eraseReleased() run that had no failures ('' before the first). */
  private async lastReleaseRun(): Promise<string> {
    const row = await this.ctx.db.selectFrom('markers').select('at').where('key', '=', RELEASE_MARKER).executeTakeFirst();
    return row?.at ?? '';
  }

  private async setLastReleaseRun(at: string): Promise<void> {
    if (await insertOnce(this.ctx.db, 'markers', { ...stamps(this.ctx), key: RELEASE_MARKER, at })) return;
    await this.ctx.db.updateTable('markers').set({ at, updated_at: at }).where('key', '=', RELEASE_MARKER).where('at', '<', at).execute();
  }

  /** H-4: once a withdrawn purpose's retention period has passed, fire retention.due once. */
  async purposeRetention(): Promise<number> {
    let count = 0;
    for (const key of Object.keys(this.purposes.all())) {
      const def = this.purposes.get(key);
      if (def.basis !== 'consent') continue;
      const cutoff = iso(addDays(this.ctx.clock.now(), -(def.retention_days ?? 0)));
      // Latest record per person is a withdrawal older than the cutoff, not reported yet.
      // Handled withdrawals are skipped in SQL, so they aren't rescanned every day.
      const withdrawals = pages((after) => this.ctx.db.selectFrom('consents as c').selectAll('c')
        .where('c.purpose_key', '=', key).where('c.action', '=', 'withdraw').where('c.at', '<=', cutoff)
        .where(({ not, exists, selectFrom }) => not(exists(
          selectFrom('consents as later').select('later.id')
            .whereRef('later.principal_type', '=', 'c.principal_type').whereRef('later.principal_id', '=', 'c.principal_id')
            .where('later.purpose_key', '=', key).where('later.action', '=', 'grant')
            // "Later" in ledger order (C-3): seq, then at, then id. Ids come from each server's clock,
            // so they alone can't order records. Only a new grant cancels the withdrawal: a deny doesn't.
            .where(sql<boolean>`(coalesce(${sql.id('later', 'seq')}, 0) > coalesce(${sql.id('c', 'seq')}, 0)
              or (coalesce(${sql.id('later', 'seq')}, 0) = coalesce(${sql.id('c', 'seq')}, 0) and (${sql.id('later', 'at')} > ${sql.id('c', 'at')}
                or (${sql.id('later', 'at')} = ${sql.id('c', 'at')} and ${sql.id('later', 'id')} > ${sql.id('c', 'id')}))))`),
        )))
        .where(({ not, exists, selectFrom }) => not(exists(
          selectFrom('markers').select('markers.id').where('markers.key', '=', concat(this.ctx, sql.lit('retention.due:'), sql.id('c', 'id'))),   // sql.id: an alias the prefix plugin must not touch
        )))
        .where('c.id', '>', after).orderBy('c.id').limit(PAGE).execute());
      for await (const w of withdrawals) {
        if (await this.mark(`retention.due:${w.id}`)) {
          this.ctx.events.emit({ event: 'retention.due', at: iso(this.ctx.clock.now()), principal: refOf(w), purpose: key, consent_id: w.id });
          count++;
        }
      }
    }
    return count;
  }

  /** H-5 (part 1): warn before inactivity erasure (Rule 8(2)). */
  async inactivityNotices(): Promise<number> {
    if (!this.ctx.config.retention.inactivity.enabled) return 0;
    const now = this.ctx.clock.now();
    let count = 0;
    for await (const [state, eraseAt] of this.candidates(addHours(now, this.noticeHours()), 'notice')) {
      if (state.notified_inactivity_at || state.restricted_at) continue;
      if (now >= addHours(eraseAt, -this.noticeHours())) {
        const won = await this.ctx.db.updateTable('principal_states').set({ notified_inactivity_at: iso(now) })
          .where('id', '=', state.id).where('notified_inactivity_at', 'is', null).executeTakeFirst();
        if (Number(won.numUpdatedRows) === 1) {
          this.ctx.events.emit({ event: 'principal.inactivity_notice', at: iso(now), principal: refOf(state), erase_at: iso(eraseAt) });
          count++;
        }
      }
    }
    return count;
  }

  /** H-5 (part 2): erase after the period, and never sooner than notice_hours after the warning. */
  async inactivityErasure(): Promise<number> {
    if (!this.ctx.config.retention.inactivity.enabled) return 0;
    const now = this.ctx.clock.now();
    let count = 0;
    for await (const [state, eraseAt] of this.candidates(now, 'erase')) {
      if (!state.notified_inactivity_at || state.restricted_at) continue;
      const earliest = addHours(new Date(state.notified_inactivity_at), this.noticeHours());
      if (now < eraseAt || now < earliest) continue;
      const ref = refOf(state);
      if (!this.personalData.canErase(ref)) {
        this.ctx.events.reportError(new SahmatiError(ErrorCode.NO_ERASURE_SOURCE,
          `Inactivity erasure skipped: no registered personal data source can erase data of principal type '${ref.type}'.`));
        continue;
      }
      // Claim the person first, so two servers running this job never both erase and emit. The
      // claim is the explicit inactivity marker (H-3 picks up held items later) and starts a new
      // erasure generation (H-6). It fails if the person came back since the scan.
      // The processor notifications (PN-1) are saved with the claim, so a crash after it cannot lose
      // them; identifiers are captured first, while the data still exists.
      const processors = Object.keys(this.ctx.config.processors);
      const identifiers = await this.processors.capture(ref, processors);
      const notifications = await this.ctx.db.transaction().execute(async (trx) => {
        const claimed = await trx.updateTable('principal_states')
          .set((eb) => ({ restricted_at: iso(now), inactivity_erased_at: iso(now), updated_at: iso(now), erasure_generation: eb('erasure_generation', '+', 1) }))
          .where('id', '=', state.id).where('restricted_at', 'is', null).where('anonymised_at', 'is', null)
          .where('notified_inactivity_at', '=', state.notified_inactivity_at).where('last_activity_at', '=', state.last_activity_at!)
          .executeTakeFirst();
        if (Number(claimed.numUpdatedRows) !== 1) return null;
        return this.processors.record(trx, ref, processors, 'principal.erased', { instruction: 'erase' }, identifiers);
      });
      if (notifications === null) continue;
      const generation = (await this.principals.state(ref))?.erasure_generation ?? 0;
      let erased: string[] = [];
      let complete = true;
      try {
        // Inside the try: one person's failing hook must not stop the job for everyone after them.
        await this.personalData.runBeforeErase(ref);
        erased = await this.personalData.erase(ref, generation);
      } catch (error) {
        complete = false;
        this.ctx.events.reportError(error);   // the rest is erased by eraseReleased() on a later run
      }
      await this.principals.scrub(ref);   // H-7
      this.processors.dispatch(notifications);
      this.ctx.events.emit({ event: 'principal.erased', at: iso(now), principal: ref, items: erased, processors });
      // Not anonymised while a source failed: eraseReleased() must still pick the person up.
      if (complete && (await this.holds.active(ref)).length === 0) await this.principals.set(ref, { anonymised_at: now });
      count++;
    }
    return count;
  }

  /**
   * People whose inactivity deadline is on or before `by`, streamed in id order.
   * deadline = max(last_activity_at, commencement) + period, so this is a plain
   * last_activity_at <= by - period filter in SQL.
   */
  private async *candidates(by: Date, stage: 'notice' | 'erase'): AsyncGenerator<[Selectable<PrincipalStateTable>, Date]> {
    const { period_days } = this.ctx.config.retention.inactivity;
    const floor = new Date(`${this.ctx.config.retention.rules_commencement}T00:00:00Z`);
    const cutoff = addDays(by, -period_days);
    if (floor > cutoff) return;   // nobody's deadline can be before commencement + period
    const rows = pages((after) => {
      let q = this.ctx.db.selectFrom('principal_states').selectAll()
        .where('last_activity_at', 'is not', null).where('last_activity_at', '<=', iso(cutoff))
        .where('anonymised_at', 'is', null).where('restricted_at', 'is', null);
      q = stage === 'notice' ? q.where('notified_inactivity_at', 'is', null) : q.where('notified_inactivity_at', 'is not', null);
      return q.where('id', '>', after).orderBy('id').limit(PAGE).execute();
    });
    for await (const s of rows) {
      const last = new Date(s.last_activity_at!);
      const start = last < floor ? floor : last;
      yield [s, addDays(start, period_days)];
    }
  }

  private noticeHours(): number {
    return Math.max(48, this.ctx.config.retention.inactivity.notice_hours);
  }

  /** Record a one-time action; false if it was already done (safe across servers). */
  private mark(key: string): Promise<boolean> {
    return insertOnce(this.ctx.db, 'markers', { ...stamps(this.ctx), key, at: iso(this.ctx.clock.now()) });
  }
}

const PAGE = 500;
const RELEASE_MARKER = 'retention.released_until';

/** Keyset pagination by id: rows are fetched PAGE at a time, never the whole table. */
async function* pages<T extends { id: string }>(fetch: (after: string) => Promise<T[]>): AsyncGenerator<T> {
  let after = '';
  for (;;) {
    const rows = await fetch(after);
    yield* rows;
    if (rows.length < PAGE) return;
    after = rows[rows.length - 1]!.id;
  }
}

/** String concatenation in the database's own syntax. */
function concat(ctx: Context, ...parts: unknown[]) {
  const mysql = /mysql/i.test(ctx.db.getExecutor().adapter.constructor.name);
  return mysql ? sql<string>`concat(${sql.join(parts)})` : sql<string>`(${sql.join(parts, sql` || `)})`;
}

function refOf(row: { principal_type: string; principal_id: string }): PrincipalRef {
  return { type: row.principal_type, id: row.principal_id };
}
