import { createHash } from 'node:crypto';
import { type Context, type Db, isDuplicate, stamps } from './context.js';
import { ErrorCode, SahmatiError } from './errors.js';
import { type Hold, hold as toHold } from './records.js';
import { iso, json, type PrincipalLike, type PrincipalRef, principalColumns, principalRef } from './support.js';

export const HOLD_KINDS = ['legal', 'rule_8_3', 'purpose'] as const;
export type HoldKind = (typeof HOLD_KINDS)[number];

/** Holds stop erasure of data that must be kept (s.8(7), s.12(3), Rule 8(3)). */
export class Holds {
  constructor(private ctx: Context) {}

  /**
   * Add a hold. `scope` lists what is held: resources ("orders/1", "disk:s3/a.pdf") or
   * "purpose:<key>" to keep a purpose running during a restriction. null = everything.
   */
  async add(p: PrincipalLike, kind: HoldKind, options?: HoldOptions | string | null, ...rest: unknown[]): Promise<Hold> {
    const o: HoldOptions = options !== null && typeof options === 'object'
      ? options
      : { law_ref: options ?? null, until: rest[0] as Date | string | null, scope: rest[1] as string[] | null, db: rest[2] as Db | undefined };
    const lawRef = o.law_ref ?? null, until = o.until ?? null, scope = o.scope ?? null, db = o.db ?? this.ctx.db;
    if (!HOLD_KINDS.includes(kind)) throw new TypeError(`Unknown hold kind '${kind}'.`);
    const row = {
      ...stamps(this.ctx), ...principalColumns(principalRef(p)), kind, law_ref: lawRef,
      until: until === null ? null : iso(new Date(until)), scope: json(scope), resource: null, resource_hash: null,
    };
    await db.insertInto('holds').values(row).execute();
    return toHold(row);
  }

  /**
   * End a hold now (H-2): its `until` becomes now, so it stops covering anything and the retention
   * job erases what it kept (H-3). The row stays as a record. Ending an already ended hold
   * changes nothing.
   */
  async release(id: string, at: Date = this.ctx.clock.now()): Promise<Hold> {
    const atIso = iso(at);
    await this.ctx.db.updateTable('holds').set({ until: atIso, updated_at: iso(this.ctx.clock.now()) })
      .where('id', '=', id).where((eb) => eb.or([eb('until', 'is', null), eb('until', '>', atIso)])).execute();
    const row = await this.ctx.db.selectFrom('holds').selectAll().where('id', '=', id).executeTakeFirst();
    if (!row) throw new SahmatiError(ErrorCode.NOT_FOUND, `Hold ${id} not found.`);
    return toHold(row);
  }

  /** Active = no end date, or an end date in the future (H-2). */
  async active(p: PrincipalLike, db: Db = this.ctx.db): Promise<Hold[]> {
    const ref = principalRef(p);
    const nowIso = iso(this.ctx.clock.now());
    const rows = await db.selectFrom('holds').selectAll()
      .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id)
      .where((eb) => eb.or([eb('until', 'is', null), eb('until', '>', nowIso)]))
      .orderBy('id').execute();
    return rows.map(toHold);
  }

  async isHeld(p: PrincipalLike, resource: string, db?: Db): Promise<boolean> {
    return (await this.active(p, db)).some((h) => covers(h, resource));
  }

  /** R-2: a hold naming "purpose:<key>" keeps that purpose allowed while restricted. */
  async coversPurpose(p: PrincipalLike, purpose: string, db?: Db): Promise<boolean> {
    return (await this.active(p, db)).some((h) => (h.scope ?? []).includes(`purpose:${purpose}`));
  }

  /**
   * Rule 8(3): logged data is kept at least a year from processing (H-1).
   * One hold row per logged resource (unique key), so each resource is kept only as long as its
   * own logs need, and concurrent logs never lose an extension: the end date only moves forward,
   * in a single conditional UPDATE.
   */
  async extendLogHold(ref: PrincipalRef, resource: string | null, until: Date, db: Db = this.ctx.db): Promise<void> {
    if (!resource) return;
    const untilIso = iso(until);
    const key = createHash('sha256').update(resource).digest('hex');
    const extend = () => db.updateTable('holds').set({ until: untilIso, updated_at: iso(this.ctx.clock.now()) })
      .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id)
      .where('resource_hash', '=', key).where('until', '<', untilIso).execute();
    const exists = async () => (await db.selectFrom('holds').select('id')
      .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id)
      .where('resource_hash', '=', key).executeTakeFirst()) !== undefined;

    if (await exists()) {
      await extend();
      return;
    }
    const row = {
      ...stamps(this.ctx), ...principalColumns(ref), kind: 'rule_8_3', law_ref: 'DPDP Rules 2025, rule 8(3)',
      until: untilIso, scope: json([resource]), resource, resource_hash: key,
    };
    try {
      await db.insertInto('holds').values(row).execute();
    } catch (error) {
      if (!isDuplicate(error)) throw error;
      await extend();   // another log created it first
    }
  }

  /** Summary for responses: kind, law_ref, until. */
  describe(holds: Hold[]) {
    return holds.map((h) => ({ kind: h.kind, law_ref: h.law_ref, until: h.until }));
  }
}

export function covers(h: Hold, resource: string): boolean {
  return h.scope === null || h.scope.includes(resource);
}

/** `holds.add(p, kind, { law_ref, until, scope })`. */
export interface HoldOptions {
  /** The law that requires keeping the data. */
  law_ref?: string | null;
  /** When the hold ends; null = until released. */
  until?: Date | string | null;
  /** Resources or "purpose:<key>" held; null = everything. */
  scope?: string[] | null;
  db?: Db;
}
