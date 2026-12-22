import { type Context, type Db, isDuplicate, stamps } from './context.js';
import { type Guardian, guardian as toGuardian, type PrincipalState, principalState } from './records.js';
import { iso, type PrincipalLike, principalColumns, principalRef } from './support.js';

export const GUARDIAN_KINDS = ['parent', 'disability_guardian'] as const;
export const VERIFICATION_METHODS = ['existing_record', 'self_declared', 'virtual_token', 'digilocker', 'court_order', 'designated_authority', 'local_committee'] as const;

export interface StateUpdate {
  is_child?: boolean;
  restricted_at?: Date | string | null;
  anonymised_at?: Date | string | null;
  last_activity_at?: Date | string | null;
  notified_inactivity_at?: Date | string | null;
}

const toCol = (v: Date | string | null | undefined) => (v instanceof Date ? iso(v) : v === undefined ? undefined : v === null ? null : iso(new Date(v)));

/** Per-person state: child flag, restriction, activity (spec: Principal state). */
export class Principals {
  constructor(private ctx: Context) {}

  async state(p: PrincipalLike, db: Db = this.ctx.db): Promise<PrincipalState | null> {
    const ref = principalRef(p);
    const row = await db.selectFrom('principal_states').selectAll()
      .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id).executeTakeFirst();
    return row ? principalState(row) : null;
  }

  /** Create or update state fields. Only these fields can be set. */
  async set(p: PrincipalLike, update: StateUpdate, db: Db = this.ctx.db): Promise<PrincipalState> {
    const ref = principalRef(p);
    const values: Record<string, unknown> = { updated_at: iso(this.ctx.clock.now()) };
    if (update.is_child !== undefined) values.is_child = update.is_child ? 1 : 0;
    for (const k of ['restricted_at', 'anonymised_at', 'last_activity_at', 'notified_inactivity_at'] as const) {
      if (k in update) values[k] = toCol(update[k]) ?? null;
    }
    // Update first, insert if there is no row. Two first writes at once (touch() and markChild()
    // on a new person) race on the unique key: the loser retries as an update.
    const write = () => db.updateTable('principal_states').set(values)
      .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id).executeTakeFirst();
    // 0 rows: no row yet (or, on MySQL, a row the update left unchanged; the insert then fails as
    // a duplicate and the update runs again, harmlessly).
    if (Number((await write()).numUpdatedRows) === 0) {
      try {
        await db.insertInto('principal_states').values({
          ...stamps(this.ctx), ...principalColumns(ref), is_child: 0, restricted_at: null, anonymised_at: null,
          last_activity_at: null, notified_inactivity_at: null, ...values,
        }).execute();
      } catch (error) {
        if (!isDuplicate(error)) throw error;
        await write();
      }
    }
    return (await this.state(ref, db))!;
  }

  /**
   * Start a new erasure for the person (H-6): the erasure generation goes up by one, so data
   * that came back after an earlier erasure is erased again. Returns the new generation.
   */
  async startErasure(p: PrincipalLike): Promise<number> {
    const ref = principalRef(p);
    await this.set(ref, {});
    await this.ctx.db.updateTable('principal_states')
      .set((eb) => ({ erasure_generation: eb('erasure_generation', '+', 1), updated_at: iso(this.ctx.clock.now()) }))
      .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id).execute();
    return (await this.state(ref))!.erasure_generation ?? 0;
  }

  /**
   * After an erasure (H-7): remove personal data Sahmati itself keeps about the person. Consent
   * records keep what was decided, for which notice and when (s.6(10)) but lose `ip` and
   * `user_agent`; closed requests lose their `details` (messages, fields to correct); nominees are
   * revoked and their name and contact cleared.
   */
  async scrub(p: PrincipalLike, db: Db = this.ctx.db): Promise<void> {
    const ref = principalRef(p);
    const now = iso(this.ctx.clock.now());
    await db.updateTable('consents').set({ ip: null, user_agent: null })
      .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id)
      .where((eb) => eb.or([eb('ip', 'is not', null), eb('user_agent', 'is not', null)])).execute();
    await db.updateTable('data_requests').set({ details: null, updated_at: now })
      .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id)
      .where('details', 'is not', null).where('status', 'in', ['completed', 'rejected']).execute();
    await db.updateTable('nominees').set((eb) => ({ name: '', contact: '', updated_at: now, revoked_at: eb.fn.coalesce('revoked_at', eb.val(now)) }))
      .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id)
      .where((eb) => eb.or([eb('name', '!=', ''), eb('contact', '!=', ''), eb('revoked_at', 'is', null)])).execute();
  }

  markChild(p: PrincipalLike, isChild = true) {
    return this.set(p, { is_child: isChild });
  }

  async isChild(p: PrincipalLike, db?: Db): Promise<boolean> {
    return Boolean((await this.state(p, db))?.is_child);
  }

  async isRestricted(p: PrincipalLike, db?: Db): Promise<boolean> {
    return Boolean((await this.state(p, db))?.restricted_at);
  }

  /** The person came back (s.8(11)); resets the inactivity clock. Call on login or use. */
  touch(p: PrincipalLike) {
    return this.set(p, { last_activity_at: this.ctx.clock.now(), notified_inactivity_at: null });
  }

  /**
   * Record a parent or lawful guardian (s.9, Rules 10–11). The app verifies; Sahmati records how.
   * `addGuardian(child, parent, { kind, method, verified, verification_ref })`; the positional
   * form `addGuardian(child, parent, kind, method, verified, verificationRef)` still works.
   */
  async addGuardian(p: PrincipalLike, guardianOf: PrincipalLike, options: GuardianOptions | GuardianOptions['kind'], ...rest: unknown[]): Promise<Guardian> {
    const o: GuardianOptions = typeof options === 'object' && options !== null
      ? options
      : { kind: options, method: rest[0] as GuardianOptions['method'], verified: rest[1] as boolean | Date | undefined, verification_ref: rest[2] as string | null | undefined };
    const { kind, method } = o;
    const verified = o.verified ?? false, verificationRef = o.verification_ref ?? null;
    if (!GUARDIAN_KINDS.includes(kind)) throw new TypeError(`Unknown guardian kind '${kind}'.`);
    if (!VERIFICATION_METHODS.includes(method)) throw new TypeError(`Unknown verification method '${method}'.`);
    const g = principalRef(guardianOf);
    const row = {
      ...stamps(this.ctx), ...principalColumns(principalRef(p)), guardian_type: g.type, guardian_id: g.id, kind,
      verification_method: method, verification_ref: verificationRef,
      verified_at: verified === true ? iso(this.ctx.clock.now()) : verified instanceof Date ? iso(verified) : null,
    };
    await this.ctx.db.insertInto('guardians').values(row).execute();
    return toGuardian(row);
  }

  async verifiedGuardian(p: PrincipalLike, guardianId: string | null | undefined, db: Db = this.ctx.db): Promise<Guardian | null> {
    if (!guardianId) return null;
    const ref = principalRef(p);
    const row = await db.selectFrom('guardians').selectAll()
      .where('id', '=', guardianId).where('principal_type', '=', ref.type).where('principal_id', '=', ref.id)
      .where('verified_at', 'is not', null).executeTakeFirst();
    return row ? toGuardian(row) : null;
  }
}

export interface GuardianOptions {
  kind: (typeof GUARDIAN_KINDS)[number];
  /** How the app verified the guardian (Rule 10). */
  method: (typeof VERIFICATION_METHODS)[number];
  /** true = verified now; a Date = verified then; false = not yet. */
  verified?: boolean | Date;
  /** Reference to the check (token id, document number). */
  verification_ref?: string | null;
}
