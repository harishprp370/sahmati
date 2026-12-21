import { type Context, insertOnce, stamps } from './context.js';
import type { Holds } from './holds.js';
import type { PersonalData } from './personal-data.js';
import type { Principals } from './principals.js';
import type { Purposes } from './purposes.js';
import type { PrincipalStateTable } from './db/schema.js';
import { addDays, addHours, iso, type PrincipalRef } from './support.js';
import type { Selectable } from 'kysely';

/**
 * Daily job (H-3, H-4, H-5; s.8(7)–(8), Rule 8). Run with a scheduler, once per day:
 *   await sahmati.retention.run();
 */
export class Retention {
  constructor(private ctx: Context, private principals: Principals, private personalData: PersonalData,
    private holds: Holds, private purposes: Purposes) {}

  async run() {
    return {
      erased: await this.eraseReleased(),
      retention_due: await this.purposeRetention(),
      inactivity_notices: await this.inactivityNotices(),
      inactivity_erased: await this.inactivityErasure(),
    };
  }

  /** H-3: after a completed erasure, erase items whose holds have ended; mark anonymised when none are left. */
  async eraseReleased(): Promise<number> {
    let count = 0;
    const pending = await this.ctx.db.selectFrom('principal_states').selectAll()
      .where('restricted_at', 'is not', null).where('anonymised_at', 'is', null).execute();
    for (const state of pending) {
      const ref = refOf(state);
      const requests = this.ctx.db.selectFrom('data_requests').select('status')
        .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id).where('type', '=', 'erasure');
      const statuses = (await requests.execute()).map((r) => r.status);
      const open = statuses.some((s) => !['completed', 'rejected'].includes(s));
      const completed = statuses.includes('completed');
      if (open || (!completed && !state.notified_inactivity_at)) continue;

      // Erase-once (H-6): only items released since, never repeated. One failing source must not
      // stop the job for everyone; it is retried on the next run.
      let erased: string[];
      try {
        erased = await this.personalData.erase(ref);
      } catch (error) {
        this.ctx.events.reportError(error);
        continue;
      }
      if (erased.length) {
        // Processors were told at the first erasure.
        this.ctx.events.emit({ event: 'principal.erased', at: iso(this.ctx.clock.now()), principal: ref, items: erased, processors: [] });
        count++;
      }
      if ((await this.holds.active(ref)).length === 0) await this.principals.set(ref, { anonymised_at: this.ctx.clock.now() });
    }
    return count;
  }

  /** H-4: once a withdrawn purpose's retention period has passed, fire retention.due once. */
  async purposeRetention(): Promise<number> {
    let count = 0;
    for (const key of Object.keys(this.purposes.all())) {
      const def = this.purposes.get(key);
      if (def.basis !== 'consent') continue;
      const cutoff = iso(addDays(this.ctx.clock.now(), -(def.retention_days ?? 0)));
      // Latest record per person is a withdrawal older than the cutoff.
      const withdrawals = await this.ctx.db.selectFrom('consents as c').selectAll('c')
        .where('c.purpose_key', '=', key).where('c.action', '=', 'withdraw').where('c.at', '<=', cutoff)
        .where(({ not, exists, selectFrom }) => not(exists(
          selectFrom('consents as later').select('later.id')
            .whereRef('later.principal_type', '=', 'c.principal_type').whereRef('later.principal_id', '=', 'c.principal_id')
            .where('later.purpose_key', '=', key).whereRef('later.id', '>', 'c.id'),
        ))).execute();
      for (const w of withdrawals) {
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
    for (const [state, eraseAt] of await this.candidates()) {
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
    for (const [state, eraseAt] of await this.candidates()) {
      if (!state.notified_inactivity_at || state.restricted_at) continue;
      const earliest = addHours(new Date(state.notified_inactivity_at), this.noticeHours());
      if (now < eraseAt || now < earliest) continue;
      const ref = refOf(state);
      await this.principals.set(ref, { restricted_at: now });
      await this.personalData.runBeforeErase(ref);
      let erased: string[] = [];
      try {
        erased = await this.personalData.erase(ref);
      } catch (error) {
        this.ctx.events.reportError(error);   // the rest is erased by eraseReleased() on a later run
      }
      this.ctx.events.emit({ event: 'principal.erased', at: iso(now), principal: ref, items: erased, processors: Object.keys(this.ctx.config.processors) });
      if ((await this.holds.active(ref)).length === 0) await this.principals.set(ref, { anonymised_at: now });
      count++;
    }
    return count;
  }

  private async candidates(): Promise<[Selectable<PrincipalStateTable>, Date][]> {
    const { period_days } = this.ctx.config.retention.inactivity;
    const floor = new Date(`${this.ctx.config.retention.rules_commencement}T00:00:00Z`);
    const rows = await this.ctx.db.selectFrom('principal_states').selectAll()
      .where('last_activity_at', 'is not', null).where('anonymised_at', 'is', null).execute();
    return rows.map((s) => {
      const last = new Date(s.last_activity_at!);
      const start = last < floor ? floor : last;
      return [s, addDays(start, period_days)] as [Selectable<PrincipalStateTable>, Date];
    });
  }

  private noticeHours(): number {
    return Math.max(48, this.ctx.config.retention.inactivity.notice_hours);
  }

  /** Record a one-time action; false if it was already done (safe across servers). */
  private mark(key: string): Promise<boolean> {
    return insertOnce(this.ctx.db, 'markers', { ...stamps(this.ctx), key, at: iso(this.ctx.clock.now()) });
  }
}

function refOf(row: { principal_type: string; principal_id: string }): PrincipalRef {
  return { type: row.principal_type, id: row.principal_id };
}
