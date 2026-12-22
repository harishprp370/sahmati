import { type Context, stamps } from './context.js';
import { ErrorCode, SahmatiError } from './errors.js';
import { type Breach, type BreachNotification, breach as toBreach, breachNotification } from './records.js';
import { addHours, iso, isoOut, json, type PrincipalLike, principalColumns, principalRef } from './support.js';

export type BreachStatus = 'open' | 'reported' | 'closed';

export const BREACH_KINDS = ['confidentiality', 'integrity', 'availability'] as const;
/** Rule 7(1)(a)–(e): what each affected person must be told. */
export const NOTICE_FIELDS = ['description', 'consequences', 'mitigation', 'safety_steps', 'contact'] as const;

export interface BreachInput {
  kind: (typeof BREACH_KINDS)[number];
  description: string;
  aware_at?: Date | string;
  occurred_at?: Date | string | null;
  location?: string | null;
  likely_impact?: string | null;
  data_items?: string[] | null;
  affected_count?: number | null;
}

/** Breach register (s.8(6), Rule 7; B-1 … B-4). Sahmati records and reminds; you send. */
export class Breaches {
  constructor(private ctx: Context) {}

  async record(input: BreachInput): Promise<Breach> {
    if (!BREACH_KINDS.includes(input.kind)) throw new TypeError(`Breach kind must be one of: ${BREACH_KINDS.join(', ')} (s.2(u)).`);
    if (!input.description) throw new TypeError('A breach needs a description (Rule 7(2)(a)).');
    const aware = input.aware_at ? new Date(input.aware_at) : this.ctx.clock.now();
    const hours = Math.max(1, Math.min(72, this.ctx.config.breach.report_hours));
    const row = {
      ...stamps(this.ctx), aware_at: iso(aware), occurred_at: input.occurred_at ? iso(new Date(input.occurred_at)) : null,
      kind: input.kind, description: input.description, location: input.location ?? null, likely_impact: input.likely_impact ?? null,
      data_items: json(input.data_items ?? null), affected_count: input.affected_count ?? null, initial_notice_at: null,
      report_due_at: iso(addHours(aware, hours)), // B-1
      extension_until: null, reported_at: null, cause: null, mitigation: null, remediation: null, findings: null,
      status: 'open', due_soon_notified_at: null, overdue_notified_at: null,
    };
    await this.ctx.db.insertInto('breaches').values(row).execute();
    const breach = toBreach(row);
    this.ctx.events.emit({ event: 'breach.recorded', at: iso(this.ctx.clock.now()), breach_id: breach.id, report_due_at: breach.report_due_at });
    return breach;
  }

  /** The Board was told "without delay" (Rule 7(2)(a)). */
  markInitialNotice(id: string, at?: Date) {
    return this.update(id, ['open', 'reported'], { initial_notice_at: iso(at ?? this.ctx.clock.now()) });
  }

  /** The Board allowed more time. Reminders fire again for the new deadline. */
  async extend(id: string, until: Date): Promise<Breach> {
    const b = await this.find(id);
    if (iso(until) <= toIso(b.report_due_at)) throw new TypeError('An extension must move the deadline later.');
    return this.update(id, ['open'], { extension_until: iso(until), report_due_at: iso(until), due_soon_notified_at: null, overdue_notified_at: null });
  }

  /** Detailed report sent to the Board. */
  markReported(id: string, details: Partial<Record<'cause' | 'mitigation' | 'remediation' | 'findings' | 'likely_impact', string>> = {}, at?: Date) {
    const allowed = Object.fromEntries(Object.entries(details).filter(([k]) => ['cause', 'mitigation', 'remediation', 'findings', 'likely_impact'].includes(k)));
    return this.update(id, ['open', 'reported'], { ...allowed, reported_at: iso(at ?? this.ctx.clock.now()), status: 'reported' });
  }

  /** Close a reported breach (B-5): an unreported one stays open so the overdue reminder still fires. */
  close(id: string) {
    return this.update(id, ['reported'], { status: 'closed' });
  }

  /** Record a notice sent to an affected person; checks Rule 7(1)(a)–(e) is covered (B-3). */
  async notify(id: string, p: PrincipalLike, channel: string, content: Partial<Record<(typeof NOTICE_FIELDS)[number], string>>): Promise<BreachNotification> {
    const filled = { ...content, contact: content.contact || this.ctx.config.contact };
    const missing = NOTICE_FIELDS.filter((f) => !filled[f]);
    if (missing.length) {
      throw new SahmatiError(ErrorCode.NOTIFICATION_INCOMPLETE, `Breach notice is missing: ${missing.join(', ')} (Rule 7(1)).`);
    }
    await this.find(id);
    const row = { ...stamps(this.ctx), ...principalColumns(principalRef(p)), breach_id: id, channel, content: json(filled)!, sent_at: iso(this.ctx.clock.now()) };
    await this.ctx.db.insertInto('breach_notifications').values(row).execute();
    return breachNotification(row);
  }

  /** Draft of the detailed Board report, Rule 7(2)(b)(i)–(vi) (B-4). */
  async reportDraft(id: string) {
    const b = await this.find(id);
    const notes = (await this.ctx.db.selectFrom('breach_notifications').selectAll().where('breach_id', '=', id).orderBy('sent_at').execute()).map(breachNotification);
    const byChannel: Record<string, number> = {};
    for (const n of notes) byChannel[n.channel] = (byChannel[n.channel] ?? 0) + 1;
    return {
      breach_id: b.id,
      aware_at: b.aware_at,
      report_due_at: b.report_due_at,
      i_details: { kind: b.kind, description: b.description, occurred_at: b.occurred_at, location: b.location, likely_impact: b.likely_impact, data_items: b.data_items, affected_count: b.affected_count },
      ii_facts_and_cause: b.cause,
      iii_mitigation: b.mitigation,
      iv_findings_about_who_caused_it: b.findings,
      v_remediation: b.remediation,
      vi_notifications: { count: notes.length, by_channel: byChannel, first_sent_at: notes[0]?.sent_at ?? null, last_sent_at: notes.at(-1)?.sent_at ?? null },
    };
  }

  /** breach.report_due_soon (24h before) and breach.report_overdue, once each (B-2). */
  async checkDeadlines(): Promise<number> {
    const now = this.ctx.clock.now();
    const nowIso = iso(now);
    const open = await this.ctx.db.selectFrom('breaches').selectAll().where('status', '=', 'open').where('reported_at', 'is', null).execute();
    let fired = 0;
    for (const b of open) {
      const due = new Date(b.report_due_at);
      if (!b.due_soon_notified_at && now >= addHours(due, -24) && now < due && (await this.claim(b.id, 'due_soon_notified_at', nowIso))) {
        this.ctx.events.emit({ event: 'breach.report_due_soon', at: nowIso, breach_id: b.id, report_due_at: isoOut(b.report_due_at) });
        fired++;
      }
      if (!b.overdue_notified_at && now > due && (await this.claim(b.id, 'overdue_notified_at', nowIso))) {
        this.ctx.events.emit({ event: 'breach.report_overdue', at: nowIso, breach_id: b.id });
        fired++;
      }
    }
    return fired;
  }

  async find(id: string): Promise<Breach> {
    const row = await this.ctx.db.selectFrom('breaches').selectAll().where('id', '=', id).executeTakeFirst();
    if (!row) throw new SahmatiError(ErrorCode.NOT_FOUND, `Breach ${id} not found.`);
    return toBreach(row);
  }

  async list(): Promise<Breach[]> {
    return (await this.ctx.db.selectFrom('breaches').selectAll().orderBy('aware_at', 'desc').execute()).map(toBreach);
  }

  /** B-5: open → reported → closed. A change from any other status fails with BREACH_STATE. */
  private async update(id: string, from: BreachStatus[], values: Record<string, unknown>): Promise<Breach> {
    const current = await this.find(id);
    const r = await this.ctx.db.updateTable('breaches').set({ ...values, updated_at: iso(this.ctx.clock.now()) })
      .where('id', '=', id).where('status', 'in', from).executeTakeFirst();
    if (Number(r.numUpdatedRows) !== 1) {
      const status = Number(r.numUpdatedRows) === 0 && from.includes(current.status as BreachStatus) ? (await this.find(id)).status : current.status;
      throw new SahmatiError(ErrorCode.BREACH_STATE, `Breach ${id} is ${status}; this needs it to be ${from.join(' or ')} (B-5).`);
    }
    return this.find(id);
  }

  /** Set the column only if empty; true if this call set it (safe across servers). */
  private async claim(id: string, column: 'due_soon_notified_at' | 'overdue_notified_at', at: string): Promise<boolean> {
    const r = await this.ctx.db.updateTable('breaches').set({ [column]: at }).where('id', '=', id).where(column, 'is', null).executeTakeFirst();
    return Number(r.numUpdatedRows) === 1;
  }
}

function toIso(v: string | null): string {
  return v ? new Date(v).toISOString() : '';
}
