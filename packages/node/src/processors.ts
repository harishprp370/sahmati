import { createHmac } from 'node:crypto';
import type { ProcessorConfig } from './config.js';
import type { Context, Db } from './context.js';
import { stamps } from './context.js';
import type { Cipher } from './crypto.js';
import type { ProcessorNotificationTable } from './db/schema.js';
import { iso, type PrincipalRef, principalColumns } from './support.js';

/** A processor notification as stored (payload decrypted; null if it cannot be read). */
export interface ProcessorNotification {
  id: string;
  processor: string;
  event: 'consent.withdrawn' | 'principal.erased';
  principal: PrincipalRef;
  channel: 'webhook' | 'handler';
  payload: Record<string, unknown> | null;
  status: 'pending' | 'delivered' | 'failed';
  attempts: number;
  last_error: string | null;
  delivered_at: string | null;
  next_attempt_at: string | null;
  created_at: string;
}

/** Tells one processor; throw (or reject) to have the send retried. */
export type Notifier = (notification: ProcessorNotification) => void | Promise<void>;

/** What a processor needs to find the person in its own system, e.g. their email. */
export type Identify = (principal: PrincipalRef, processor: string) => Record<string, unknown> | Promise<Record<string, unknown>>;

/** Sends per notification, including the first (as the Laravel package). */
export const MAX_ATTEMPTS = 6;
/** Wait before the 2nd … 6th try: 1 min, 5 min, 15 min, 1 h, 6 h. */
export const BACKOFF_SECONDS = [60, 300, 900, 3600, 21600];
/** A claimed send not finished in this time (the process died) can be claimed again. */
const LEASE_MS = 5 * 60_000;

type Outcome = 'delivered' | 'retry' | 'failed' | 'skipped';

/**
 * Processor notifications (PN-1 … PN-4): the outbox for s.6(6) and s.8(7)(b).
 *
 * A row per processor is written in the same transaction as the withdrawal or erasure, then sent
 * after commit. Rows that were never sent (the process stopped) or whose send failed are sent by
 * `deliverPending()`, which claims each row with a conditional update, so several servers can
 * run it at once. Delivery is at least once: processors should de-duplicate on `delivery_id`.
 */
export class Processors {
  private inflight = new Set<Promise<unknown>>();

  constructor(
    private ctx: Context,
    private cipher: Cipher | null,
    private notifiers: Record<string, Notifier>,
    private identify: Identify | null,
  ) {}

  /** Processors with a `notify` setting. */
  configured(): Record<string, ProcessorConfig> {
    return Object.fromEntries(Object.entries(this.ctx.config.processors).filter(([, p]) => p.notify?.webhook || p.notify?.handler));
  }

  /**
   * Identifiers for each listed processor that has a `notify` setting. Call before the data is
   * erased; the result goes to `record()`.
   */
  async capture(ref: PrincipalRef, processors: string[]): Promise<Record<string, Record<string, unknown>>> {
    const out: Record<string, Record<string, unknown>> = {};
    if (!this.identify) return out;
    const configured = this.configured();
    for (const key of processors) if (configured[key]) out[key] = { ...(await this.identify(ref, key)) };
    return out;
  }

  /** Write one row per listed processor with a `notify` setting, on `db` (the caller's transaction). */
  async record(db: Db, ref: PrincipalRef, processors: string[], event: ProcessorNotification['event'],
    extra: Record<string, unknown>, identifiers: Record<string, Record<string, unknown>>): Promise<string[]> {
    const configured = this.configured();
    const ids: string[] = [];
    for (const key of processors) {
      const processor = configured[key];
      if (!processor) continue;   // no notify setting: the app handles this processor itself
      const s = stamps(this.ctx);
      const payload = {
        event, processor: key, principal: { type: ref.type, id: ref.id }, identifiers: identifiers[key] ?? {},
        data_items: processor.data_items ?? [], at: s.created_at, ...extra,
      };
      await db.insertInto('processor_notifications').values({
        ...s, ...principalColumns(ref), processor: key, event, channel: processor.notify?.webhook ? 'webhook' : 'handler',
        payload: this.seal(payload), status: 'pending', attempts: 0, last_error: null, delivered_at: null,
        next_attempt_at: s.created_at, claimed_until: null,
      }).execute();
      ids.push(s.id);
    }
    return ids;
  }

  /** After commit: try to send these rows now, in the background. */
  dispatch(ids: string[]): void {
    for (const id of ids) this.track(this.attempt(id).catch((e) => this.ctx.events.reportError(e)));
  }

  /**
   * Send every row that is due: never sent, or failed and its backoff is over. Run it every few
   * minutes (`checkDeadlines()` does). Safe on several servers at once.
   */
  async deliverPending(limit = 500): Promise<{ delivered: number; retrying: number; failed: number }> {
    const result = { delivered: 0, retrying: 0, failed: 0 };
    const now = iso(this.ctx.clock.now());
    const due = await this.ctx.db.selectFrom('processor_notifications').select('id')
      .where('status', '=', 'pending').where('next_attempt_at', '<=', now)
      .where((eb) => eb.or([eb('claimed_until', 'is', null), eb('claimed_until', '<=', now)]))
      .orderBy('next_attempt_at').orderBy('id').limit(limit).execute();
    for (const { id } of due) {
      const outcome = await this.attempt(id);
      if (outcome === 'delivered') result.delivered++;
      else if (outcome === 'retry') result.retrying++;
      else if (outcome === 'failed') result.failed++;
    }
    return result;
  }

  /** Send again everything that gave up (status `failed`), from attempt 0. */
  async retryFailed(): Promise<number> {
    const now = iso(this.ctx.clock.now());
    const r = await this.ctx.db.updateTable('processor_notifications')
      .set({ status: 'pending', attempts: 0, next_attempt_at: now, claimed_until: null, updated_at: now })
      .where('status', '=', 'failed').executeTakeFirst();
    return Number(r.numUpdatedRows);
  }

  async find(id: string): Promise<ProcessorNotification | null> {
    const row = await this.ctx.db.selectFrom('processor_notifications').selectAll().where('id', '=', id).executeTakeFirst();
    return row ? this.toRecord(row) : null;
  }

  /** Every notification about one person, oldest first. */
  async forPrincipal(ref: PrincipalRef): Promise<ProcessorNotification[]> {
    const rows = await this.ctx.db.selectFrom('processor_notifications').selectAll()
      .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id).orderBy('id').execute();
    return rows.map((r) => this.toRecord(r));
  }

  /** Resolves when the sends started after commit have finished (tests, graceful shutdown). */
  async idle(): Promise<void> {
    while (this.inflight.size) await Promise.allSettled([...this.inflight]);
  }

  /** "sha256=<hex>" over "<timestamp>.<body>", as the Laravel package; processors should reject old timestamps. */
  static signature(secret: string, timestamp: string, body: string): string {
    return `sha256=${createHmac('sha256', secret).update(`${timestamp}.${body}`).digest('hex')}`;
  }

  /** Encrypted when an encryptionKey is set (identifiers are personal data). */
  seal(value: unknown): string {
    const plain = JSON.stringify(value);
    return this.cipher ? this.cipher.encrypt(plain) : plain;
  }

  unseal<T>(value: string): T {
    return JSON.parse(this.cipher ? this.cipher.decrypt(value) : value) as T;
  }

  private track(p: Promise<unknown>): void {
    this.inflight.add(p);
    void p.finally(() => this.inflight.delete(p));
  }

  /** Claim the row, send it once, record the outcome. */
  private async attempt(id: string): Promise<Outcome> {
    const start = this.ctx.clock.now();
    const now = iso(start);
    const lease = iso(new Date(start.getTime() + LEASE_MS));
    const claimed = await this.ctx.db.updateTable('processor_notifications')
      .set((eb) => ({ attempts: eb('attempts', '+', 1), claimed_until: lease, updated_at: now }))
      .where('id', '=', id).where('status', '=', 'pending').where('next_attempt_at', '<=', now)
      .where((eb) => eb.or([eb('claimed_until', 'is', null), eb('claimed_until', '<=', now)]))
      .executeTakeFirst();
    if (Number(claimed.numUpdatedRows) !== 1) return 'skipped';   // sent, not due, or another server has it
    const row = await this.ctx.db.selectFrom('processor_notifications').selectAll().where('id', '=', id).executeTakeFirstOrThrow();
    const attempts = Number(row.attempts);

    let payload: Record<string, unknown>;
    try {
      payload = this.unseal<Record<string, unknown>>(row.payload);
      await this.send(row, payload);
    } catch (error) {
      const message = String((error as Error)?.message ?? error).slice(0, 2000);
      const at = this.ctx.clock.now();
      if (attempts >= MAX_ATTEMPTS) {
        await this.ctx.db.updateTable('processor_notifications')
          .set({ status: 'failed', last_error: message, claimed_until: null, updated_at: iso(at) }).where('id', '=', id).execute();
        this.ctx.events.emit({ event: 'processor.notification_failed', at: iso(at), principal: { type: row.principal_type, id: row.principal_id },
          notification_id: id, processor: row.processor, source_event: row.event, attempts, error: message });
        return 'failed';
      }
      const wait = BACKOFF_SECONDS[Math.min(attempts, BACKOFF_SECONDS.length) - 1]! * 1000;
      await this.ctx.db.updateTable('processor_notifications')
        .set({ last_error: message, next_attempt_at: iso(new Date(at.getTime() + wait)), claimed_until: null, updated_at: iso(at) })
        .where('id', '=', id).execute();
      return 'retry';
    }

    // Delivered: keep the proof, drop the identifiers (personal data).
    const { identifiers: _dropped, ...proof } = payload;
    const at = iso(this.ctx.clock.now());
    await this.ctx.db.updateTable('processor_notifications')
      .set({ status: 'delivered', delivered_at: at, last_error: null, claimed_until: null, payload: this.seal(proof), updated_at: at })
      .where('id', '=', id).execute();
    return 'delivered';
  }

  private async send(row: ProcessorNotificationTable, payload: Record<string, unknown>): Promise<void> {
    const notify = this.ctx.config.processors[row.processor]?.notify;
    if (notify?.webhook) return this.webhook(row, payload, notify.webhook, notify);
    if (notify?.handler) {
      const handler = this.notifiers[notify.handler];
      if (!handler) throw new Error(`No notifier '${notify.handler}' was passed to createSahmati({ notifiers }).`);
      await handler({ ...this.toRecord(row), payload });
      return;
    }
    throw new Error(`Processor '${row.processor}' has no notify setting any more.`);
  }

  private async webhook(row: ProcessorNotificationTable, payload: Record<string, unknown>, url: string,
    notify: NonNullable<ProcessorConfig['notify']>): Promise<void> {
    const body = JSON.stringify({ ...payload, delivery_id: row.id });
    const timestamp = String(Math.floor(this.ctx.clock.now().getTime() / 1000));
    const headers: Record<string, string> = {
      'Content-Type': 'application/json', 'X-Sahmati-Event': row.event, 'X-Sahmati-Delivery': row.id, 'X-Sahmati-Timestamp': timestamp,
    };
    // Never send personal data unsigned: the processor could not tell it from a forgery.
    if (!notify.secret) throw new Error(`Processor '${row.processor}' has a webhook but no notify.secret; not sent.`);
    headers['X-Sahmati-Signature'] = Processors.signature(notify.secret, timestamp, body);
    const response = await fetch(url, {
      method: 'POST', body, headers: { ...headers, ...(notify.headers ?? {}) },
      signal: AbortSignal.timeout((notify.timeout ?? 15) * 1000), redirect: 'error',
    });
    await response.body?.cancel();
    if (!response.ok) throw new Error(`Webhook returned HTTP ${response.status}.`);
  }

  private toRecord(row: ProcessorNotificationTable): ProcessorNotification {
    let payload: Record<string, unknown> | null = null;
    try {
      payload = this.unseal(row.payload);
    } catch {
      payload = null;   // written with a key that is no longer configured
    }
    return {
      id: row.id, processor: row.processor, event: row.event as ProcessorNotification['event'],
      principal: { type: row.principal_type, id: row.principal_id }, channel: row.channel as ProcessorNotification['channel'],
      payload, status: row.status as ProcessorNotification['status'], attempts: Number(row.attempts), last_error: row.last_error,
      delivered_at: row.delivered_at, next_attempt_at: row.next_attempt_at, created_at: row.created_at,
    };
  }
}
