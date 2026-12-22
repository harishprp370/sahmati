import { type Context, type Db, insertOnce, stamps } from './context.js';
import type { Consents } from './consents.js';
import { Cipher } from './crypto.js';
import { ErrorCode, SahmatiError } from './errors.js';
import type { Holds } from './holds.js';
import type { Logs } from './logs.js';
import type { PersonalData } from './personal-data.js';
import type { Principals } from './principals.js';
import type { Processors } from './processors.js';
import type { Purposes } from './purposes.js';
import { type DataRequest, dataRequest } from './records.js';
import type { SahmatiEvent } from './events.js';
import { addDays, iso, json, type PrincipalLike, type PrincipalRef, parseJson, principalColumns, principalRef } from './support.js';

export const REQUEST_TYPES = ['access', 'correction', 'completion', 'update', 'erasure', 'grievance', 'nomination'] as const;
export type RequestType = (typeof REQUEST_TYPES)[number];
export const REJECT_REASONS = ['unverifiable', 'frivolous', 'legal_retention', 'not_a_principal', 'other'] as const;
export type RejectReason = (typeof REJECT_REASONS)[number];
const CLOSED = ['completed', 'rejected'];
const EXPORTS_MARKER = 'requests.exports_expired_until';

/** Rights requests (ss.11–14, Rules 9 and 14; R-1 … R-8). */
export class Requests {
  private running = new Map<string, Promise<unknown>>();

  constructor(
    private ctx: Context,
    private principals: Principals,
    private personalData: PersonalData,
    private holds: Holds,
    private logs: Logs,
    private consents: Consents,
    private purposes: Purposes,
    private cipher: Cipher | null,
    private processors: Processors,
  ) {}

  /** Open a request. The app verifies identity first and says how (`identityMethod`). */
  async open(p: PrincipalLike, type: RequestType, identityMethod: string, details: Record<string, unknown> = {},
    actor: 'self' | 'guardian' | 'nominee' = 'self'): Promise<DataRequest> {
    if (!REQUEST_TYPES.includes(type)) throw new TypeError(`Unknown request type '${type}'.`);
    const ref = principalRef(p);
    const s = stamps(this.ctx);
    const row = {
      ...s, ...principalColumns(ref), type, status: 'open', actor, identity_method: identityMethod,
      details: Object.keys(details).length ? json(details) : null,
      due_at: iso(addDays(this.ctx.clock.now(), this.ctx.config.requests.response_days)), // R-1
      rejected_reason: null, rejected_note: null, response: null, progress: null, overdue_notified_at: null, completed_at: null, handled_by: null,
    };
    // The request and the restriction are saved together (R-2), and events go out after commit.
    await this.principals.set(ref, {});   // the state row exists before the transaction
    await this.ctx.db.transaction().execute(async (trx) => {
      // R-9: a cap on open requests per person, so one account can't flood the queue. The person's
      // state row is locked first (a no-op update), so parallel opens count one after another.
      await trx.updateTable('principal_states').set((eb) => ({ updated_at: eb.ref('updated_at') }))
        .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id).execute();
      const open = await trx.selectFrom('data_requests').select((eb) => eb.fn.countAll<number>().as('n'))
        .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id).where('status', 'not in', CLOSED).executeTakeFirst();
      if (Number(open?.n ?? 0) >= this.ctx.config.requests.max_open) {
        throw new SahmatiError(ErrorCode.TOO_MANY_OPEN_REQUESTS,
          `This person already has ${this.ctx.config.requests.max_open} open requests; close some before opening more (R-9).`);
      }
      // R-10: one erasure at a time, so data is erased and processors are told once.
      if (type === 'erasure') {
        const erasure = await trx.selectFrom('data_requests').select('id')
          .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id).where('type', '=', 'erasure')
          .where('status', 'not in', CLOSED).executeTakeFirst();
        if (erasure) throw new SahmatiError(ErrorCode.ERASURE_ALREADY_OPEN, `This person already has an open erasure request (${erasure.id}) (R-10).`);
      }
      await trx.insertInto('data_requests').values(row).execute();
      if (type === 'erasure') await this.principals.set(ref, { restricted_at: this.ctx.clock.now() }, trx);
    });
    const request = this.toRecord(row);

    this.emit({ event: 'request.opened', at: s.created_at, principal: ref, request_id: request.id, type, due_at: request.due_at });
    if (type === 'erasure') this.emit({ event: 'principal.restricted', at: s.created_at, principal: ref, request_id: request.id });
    return request;
  }

  /** Mark as being worked on. `by`: your staff reference, saved as `handled_by`. */
  async start(id: string, options: HandledBy = {}): Promise<DataRequest> {
    const updated = await this.ctx.db.updateTable('data_requests').set({ status: 'in_progress', updated_at: iso(this.ctx.clock.now()), ...handler(options) })
      .where('id', '=', id).where('status', 'not in', CLOSED).executeTakeFirst();
    if (Number(updated.numUpdatedRows) !== 1) throw closed(id, (await this.find(id)).status);
    return this.find(id);
  }

  /**
   * Complete (R-3, R-4, R-5, R-8). Access and erasure are carried out here; for the other types
   * the app makes the change first, then calls this. For erasure, see runErasure: a failing
   * source leaves the request in progress, and calling this again retries just that source.
   */
  async complete(id: string, response: Record<string, unknown> = {}, options: HandledBy = {}): Promise<DataRequest> {
    return this.once(id, async () => {
      const request = await this.openRequest(id);
      if (request.type === 'erasure') {
        const ref: PrincipalRef = { type: request.principal_type, id: request.principal_id };
        if (!this.personalData.canErase(ref)) {
          throw new SahmatiError(ErrorCode.NO_ERASURE_SOURCE,
            `No registered personal data source can erase data of principal type '${ref.type}'; the request stays open.`);
        }
        return this.runErasure(request, response, options);
      }

      const ref: PrincipalRef = { type: request.principal_type, id: request.principal_id };
      const out: Record<string, unknown> = { ...response };
      if (request.type === 'access') out.export = await this.export(ref);
      if (request.type === 'nomination') {
        const d = request.details ?? {};
        if (!d.name || !d.contact) throw new TypeError('A nomination needs details.name and details.contact (s.14).');
      }

      const done = await this.ctx.db.transaction().execute(async (trx) => {
        const now = iso(this.ctx.clock.now());
        await this.close(trx, id, { status: 'completed', response: this.encode(withContact(this.ctx.config.contact, out)), completed_at: now, updated_at: now, ...handler(options) });
        if (request.type === 'nomination') {
          const d = request.details ?? {};
          await trx.insertInto('nominees').values({ ...stamps(this.ctx), ...principalColumns(ref), name: String(d.name), contact: String(d.contact), added_at: now, revoked_at: null }).execute();
        }
        return this.find(id, trx);
      });

      this.emit({ event: 'request.completed', at: iso(this.ctx.clock.now()), principal: ref, request_id: id, type: done.type, holds: [] });
      return done;
    });
  }

  /**
   * Erasure (R-3): each source runs outside any transaction and its outcome is saved on the
   * request. If one throws, the request stays `in_progress` with that source marked failed, and
   * the error is rethrown; calling complete() again retries only the failed sources.
   */
  private async runErasure(request: DataRequest, response: Record<string, unknown>, options: HandledBy): Promise<DataRequest> {
    const id = request.id;
    const ref: PrincipalRef = { type: request.principal_type, id: request.principal_id };
    const progress: { sources: Record<string, { status: 'done' | 'failed'; error?: string; at: string }>; response?: Record<string, unknown>;
      generation?: number; identifiers?: string } = { sources: {}, ...(request.progress ?? {}) };
    progress.response = { ...(progress.response ?? {}), ...response };

    // What processors need to find the person (PN-3), captured before anything is erased and kept
    // (sealed) on the request, so a retry after a crash still has it.
    progress.identifiers ??= this.processors.seal(await this.processors.capture(ref, this.allProcessors()));
    if (request.progress === null) await this.personalData.runBeforeErase(ref);   // first attempt only
    // Each request is a new erasure (H-6); retries keep its generation.
    progress.generation ??= request.progress === null
      ? await this.principals.startErasure(ref)
      : ((await this.principals.state(ref))?.erasure_generation ?? 0);
    const save = async () => {
      const now = iso(this.ctx.clock.now());
      const updated = await this.ctx.db.updateTable('data_requests').set({ status: 'in_progress', progress: json(progress), updated_at: now })
        .where('id', '=', id).where('status', 'not in', CLOSED).executeTakeFirst();
      if (Number(updated.numUpdatedRows) !== 1) throw closed(id, (await this.find(id)).status);
    };
    await save();

    let failure: unknown = null;
    for (const name of this.personalData.names()) {
      if (progress.sources[name]?.status === 'done') continue;
      try {
        await this.personalData.eraseSource(name, ref, progress.generation, id);
        progress.sources[name] = { status: 'done', at: iso(this.ctx.clock.now()) };
      } catch (error) {
        progress.sources[name] = { status: 'failed', error: String((error as Error)?.message ?? error).slice(0, 500), at: iso(this.ctx.clock.now()) };
        failure ??= error;
      }
      await save();
    }
    if (failure !== null) throw failure;

    const erased = (await this.ctx.db.selectFrom('erasures').select('resource').where('request_id', '=', id).orderBy('id').execute()).map((r) => r.resource);
    const holds = this.holds.describe(await this.holds.active(ref));
    let identifiers: Record<string, Record<string, unknown>> = {};
    try {
      identifiers = this.processors.unseal(progress.identifiers);
    } catch (error) {
      this.ctx.events.reportError(error);   // sealed with a key no longer configured: send without them
    }
    let notifications: string[] = [];
    const done = await this.ctx.db.transaction().execute(async (trx) => {
      const now = iso(this.ctx.clock.now());
      const out = { ...progress.response, erased, ...(holds.length ? { holds } : {}) };
      await this.close(trx, id, { status: 'completed', response: this.encode(withContact(this.ctx.config.contact, out)), completed_at: now, updated_at: now, progress: json({ sources: progress.sources }), ...handler(options) });
      if (holds.length === 0) await this.principals.set(ref, { anonymised_at: now }, trx);
      await this.wipeExports(ref, trx);
      await this.principals.scrub(ref, trx);   // H-7
      // Saved with the completion (PN-1): s.8(7)(b) survives a crash after commit.
      notifications = await this.processors.record(trx, ref, this.allProcessors(), 'principal.erased', { instruction: 'erase' }, identifiers);
      return this.find(id, trx);
    });
    this.processors.dispatch(notifications);

    const at = iso(this.ctx.clock.now());
    this.emit({ event: 'principal.erased', at, principal: ref, items: erased, processors: this.allProcessors() });
    this.emit({ event: 'request.completed', at, principal: ref, request_id: id, type: done.type, holds });
    return done;
  }

  private async close(trx: Db, id: string, values: Record<string, unknown>): Promise<void> {
    const updated = await trx.updateTable('data_requests').set(values).where('id', '=', id).where('status', 'not in', CLOSED).executeTakeFirst();
    if (Number(updated.numUpdatedRows) !== 1) throw closed(id);
  }

  /**
   * Reject with a reason (R-6, s.15). A rejected erasure lifts the restriction. An erasure that has
   * started (some data may already be gone) cannot be rejected: finish it with complete() (R-6).
   */
  async reject(id: string, reason: RejectReason | null | undefined, note: string | null = null, options: HandledBy = {}): Promise<DataRequest> {
    if (!reason || !REJECT_REASONS.includes(reason)) {
      throw new SahmatiError(ErrorCode.REJECT_NEEDS_REASON, `A rejection needs a reason: ${REJECT_REASONS.join(', ')} (R-6).`);
    }
    return this.once(id, async () => {
      const request = await this.openRequest(id);
      if (request.type === 'erasure' && request.progress !== null) {
        throw new SahmatiError(ErrorCode.ERASURE_STARTED, `Erasure request ${id} has started erasing data; finish it with complete() (R-6).`);
      }
      const ref: PrincipalRef = { type: request.principal_type, id: request.principal_id };
      const done = await this.ctx.db.transaction().execute(async (trx) => {
        const now = iso(this.ctx.clock.now());
        const updated = await trx.updateTable('data_requests')
          .set({ status: 'rejected', rejected_reason: reason, rejected_note: note, response: this.encode(withContact(this.ctx.config.contact, { reason, note })), updated_at: now, ...handler(options) })
          .where('id', '=', id).where('status', 'not in', CLOSED).where('progress', 'is', null).executeTakeFirst();
        if (Number(updated.numUpdatedRows) !== 1) throw closed(id);
        if (request.type === 'erasure' && !(await this.hasOpenErasure(ref, trx))) {
          await this.principals.set(ref, { restricted_at: null }, trx);
        }
        return this.find(id, trx);
      });
      this.emit({ event: 'request.rejected', at: iso(this.ctx.clock.now()), principal: ref, request_id: id, reason });
      return done;
    });
  }

  /** Everything Sahmati knows about the person, for an access request (s.11, R-4). */
  async export(p: PrincipalLike): Promise<Record<string, unknown>> {
    const ref = principalRef(p);
    const purposes: Record<string, unknown> = {};
    for (const key of Object.keys(this.purposes.all())) {
      const def = this.purposes.get(key);
      purposes[key] = {
        name: def.name, basis: def.basis, data_items: def.data_items,
        consent: def.basis === 'consent' ? await this.consents.state(ref, key) : null,
      };
    }
    const bundle = {
      principal: ref,
      generated_at: iso(this.ctx.clock.now()),
      personal_data: await this.personalData.export(ref),
      processing: {
        purposes,
        consent_history: (await this.consents.history(ref)).map((c) => ({
          purpose_key: c.purpose_key, action: c.action, actor: c.actor, source: c.source, notice_id: c.notice_id, at: c.at,
        })),
      },
      shared_with: (await this.logs.sharingFor(ref)).map((s) => ({
        recipient_id: s.recipient_id, recipient_kind: s.recipient_kind, data_items: s.data_items, purpose_key: s.purpose_key, at: s.at,
      })),
      contact: this.ctx.config.contact,
    };
    await this.logs.log(ref, 'export'); // L-2 (an export is not data to hold)
    return bundle;
  }

  /** request.overdue once per late request (R-7). Safe across servers. */
  async checkDeadlines(): Promise<number> {
    const now = iso(this.ctx.clock.now());
    const late = await this.ctx.db.selectFrom('data_requests').selectAll()
      .where('status', 'not in', CLOSED).where('due_at', '<', now).where('overdue_notified_at', 'is', null).execute();
    let fired = 0;
    for (const row of late) {
      const won = await this.ctx.db.updateTable('data_requests').set({ overdue_notified_at: now })
        .where('id', '=', row.id).where('overdue_notified_at', 'is', null).executeTakeFirst();
      if (Number(won.numUpdatedRows) === 1) {
        this.emit({ event: 'request.overdue', at: now, principal: { type: row.principal_type, id: row.principal_id }, request_id: row.id, due_at: row.due_at });
        fired++;
      }
    }
    return fired;
  }

  async find(id: string, db: Db = this.ctx.db): Promise<DataRequest> {
    const row = await db.selectFrom('data_requests').selectAll().where('id', '=', id).executeTakeFirst();
    if (!row) throw new SahmatiError(ErrorCode.NOT_FOUND, `Request ${id} not found.`);
    return this.toRecord(row);
  }

  /**
   * A person's requests, newest first. Access exports are not decrypted here: their `response`
   * is null and `export_state` says whether one can be fetched with find(). Page with `limit` and
   * `before` (the id of the last request of the previous page).
   */
  async forPrincipal(p: PrincipalLike, page: { limit?: number; before?: string } = {}): Promise<DataRequest[]> {
    const ref = principalRef(p);
    let q = this.ctx.db.selectFrom('data_requests').selectAll()
      .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id).orderBy('id', 'desc');
    if (page.before) q = q.where('id', '<', page.before);
    if (page.limit) q = q.limit(page.limit);
    return (await q.execute()).map((r) => this.toRecord(r, false));
  }

  /** One of the person's requests, or null if it is not theirs (full record: exports decrypted). */
  async findFor(p: PrincipalLike, id: string): Promise<DataRequest | null> {
    const ref = principalRef(p);
    const row = await this.ctx.db.selectFrom('data_requests').selectAll()
      .where('id', '=', id).where('principal_type', '=', ref.type).where('principal_id', '=', ref.id).executeTakeFirst();
    return row ? this.toRecord(row) : null;
  }

  async hasOpenErasure(ref: PrincipalRef, db: Db = this.ctx.db): Promise<boolean> {
    const row = await db.selectFrom('data_requests').select('id')
      .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id)
      .where('type', '=', 'erasure').where('status', 'not in', CLOSED).executeTakeFirst();
    return Boolean(row);
  }

  private async openRequest(id: string): Promise<DataRequest> {
    const request = await this.find(id);
    if (CLOSED.includes(request.status)) throw closed(id, request.status);
    return request;
  }

  /**
   * Access exports are copies of the person's data: replace those completed more than
   * `requests.export_days` ago with an `expired` marker (review 2.4). Only exports that became due
   * since the last run are read, so old ones are not rescanned daily.
   */
  async expireExports(): Promise<number> {
    const days = this.ctx.config.requests.export_days;
    const cutoff = iso(addDays(this.ctx.clock.now(), -days));
    const since = (await this.ctx.db.selectFrom('markers').select('at').where('key', '=', EXPORTS_MARKER).executeTakeFirst())?.at ?? '';
    const expired = JSON.stringify({ contact: this.ctx.config.contact, export: 'expired' });
    let count = 0;
    let after = '';
    for (;;) {
      const rows = await this.ctx.db.selectFrom('data_requests').select(['id', 'response'])
        .where('type', '=', 'access').where('status', '=', 'completed').where('response', 'is not', null)
        .where('completed_at', '<=', cutoff).where('completed_at', '>', since)
        .where('id', '>', after).orderBy('id').limit(500).execute();
      for (const r of rows) {
        after = r.id;
        if (isErasedMarker(r.response!)) continue;
        const u = await this.ctx.db.updateTable('data_requests').set({ response: expired })
          .where('id', '=', r.id).where('response', '=', r.response).executeTakeFirst();
        count += Number(u.numUpdatedRows);
      }
      if (rows.length < 500) break;
    }
    const now = iso(this.ctx.clock.now());
    if (!(await insertOnce(this.ctx.db, 'markers', { ...stamps(this.ctx), key: EXPORTS_MARKER, at: cutoff }))) {
      await this.ctx.db.updateTable('markers').set({ at: cutoff, updated_at: now }).where('key', '=', EXPORTS_MARKER).where('at', '<', cutoff).execute();
    }
    return count;
  }

  /** Earlier access exports hold copies of the data: wipe them on erasure. */
  private async wipeExports(ref: PrincipalRef, db: Db): Promise<void> {
    const rows = await db.selectFrom('data_requests').select(['id', 'response'])
      .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id)
      .where('type', '=', 'access').where('response', 'is not', null).execute();
    // Overwritten without decrypting, so an export written with a key that is gone is wiped too.
    // The marker holds no personal data and is stored plain, so lists can tell it apart.
    const erased = JSON.stringify({ contact: this.ctx.config.contact, export: 'erased' });
    for (const r of rows) {
      if (r.response === erased) continue;
      await db.updateTable('data_requests').set({ response: erased }).where('id', '=', r.id).execute();
    }
  }

  /**
   * Re-encrypt stored responses with the current `encryptionKey` (after a key change, or to
   * encrypt responses stored before a key was set). Run it after deploying a new key with the
   * old one in `previousEncryptionKeys`; once it reports `unreadable: 0`, the old key can go.
   * Works in batches and is safe to run again or alongside requests.
   */
  async reencrypt(batchSize = 200): Promise<{ reencrypted: number; unreadable: number }> {
    const cipher = this.cipher;
    if (!cipher) throw new TypeError('reencrypt() needs an encryptionKey.');
    let reencrypted = 0;
    let unreadable = 0;
    let after = '';
    for (;;) {
      const rows = await this.ctx.db.selectFrom('data_requests').select(['id', 'response'])
        .where('response', 'is not', null).where('id', '>', after).orderBy('id').limit(batchSize).execute();
      if (rows.length === 0) return { reencrypted, unreadable };
      for (const { id, response } of rows) {
        after = id;
        if (!response || cipher.isCurrent(response) || isErasedMarker(response)) continue;
        let plain: string;
        try {
          plain = cipher.decrypt(response);
        } catch {
          unreadable++;
          continue;
        }
        // Only if unchanged since read: a concurrent wipe or completion wins.
        const r = await this.ctx.db.updateTable('data_requests').set({ response: cipher.encrypt(plain) })
          .where('id', '=', id).where('response', '=', response).executeTakeFirst();
        reencrypted += Number(r.numUpdatedRows);
      }
    }
  }

  private encode(value: Record<string, unknown>): string {
    const text = JSON.stringify(value);
    return this.cipher ? this.cipher.encrypt(text) : text;
  }

  /** Never throws: a response no configured key can read comes back marked unreadable. */
  private decode(value: string | null, type: string): Record<string, any> | null {
    if (!value) return null;
    try {
      if (Cipher.isEncrypted(value) && !this.cipher) throw new Error('no encryptionKey configured');
      return parseJson(this.cipher ? this.cipher.decrypt(value) : value, null);
    } catch {
      const contact = this.ctx.config.contact;
      return type === 'access' ? { contact, unreadable: true, export: 'unreadable' } : { contact, unreadable: true };
    }
  }

  /** `full: false` (lists) leaves access exports encrypted and says only what state they are in. */
  private toRecord(row: Parameters<typeof dataRequest>[0], full = true): DataRequest {
    const stored = row.response;
    let response: Record<string, any> | null;
    let state: DataRequest['export_state'] = null;
    if (row.type === 'access' && stored && !full) {
      response = null;
      if (isErasedMarker(stored)) state = parseJson<any>(stored, null).export;
      else if (Cipher.isEncrypted(stored)) state = this.cipher?.canDecrypt(stored) ? 'available' : 'unreadable';
      else state = exportState(parseJson(stored, null));
    } else {
      response = this.decode(stored, row.type);
      if (row.type === 'access' && response) state = exportState(response);
    }
    return { ...dataRequest({ ...row, response: response ? JSON.stringify(response) : null }), export_state: state };
  }

  private allProcessors(): string[] {
    return Object.keys(this.ctx.config.processors);
  }

  private emit(e: SahmatiEvent): void {
    this.ctx.events.emit(e);
  }

  /** One complete/reject at a time per request in this process. */
  private async once<T>(id: string, fn: () => Promise<T>): Promise<T> {
    const prev = this.running.get(id) ?? Promise.resolve();
    const run = prev.catch(() => undefined).then(fn);
    this.running.set(id, run);
    try {
      return await run;
    } finally {
      if (this.running.get(id) === run) this.running.delete(id);
    }
  }
}

/** An export replaced by the erased or expired marker (plain JSON, no personal data). */
function isErasedMarker(stored: string): boolean {
  if (Cipher.isEncrypted(stored)) return false;
  const e = parseJson<any>(stored, null)?.export;
  return e === 'erased' || e === 'expired';
}

function exportState(response: Record<string, any> | null): DataRequest['export_state'] {
  const e = response?.export;
  if (e === 'erased' || e === 'expired' || e === 'unreadable') return e;
  return typeof e === 'object' && e !== null ? 'available' : null;
}

function withContact(contact: string, response: Record<string, unknown>) {
  return { contact, ...response }; // R-5, Rule 9
}

function closed(id: string, status = 'closed') {
  return new SahmatiError(ErrorCode.REQUEST_CLOSED, `Request ${id} is already ${status}.`);
}

/** Who handled a request: your staff reference (an id or email), saved as `handled_by`. */
export interface HandledBy { by?: string | null }

function handler(options: HandledBy): { handled_by?: string } {
  return options.by ? { handled_by: String(options.by) } : {};
}
