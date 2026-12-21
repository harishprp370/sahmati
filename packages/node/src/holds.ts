import { type Context, type Db, stamps } from './context.js';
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
  async add(p: PrincipalLike, kind: HoldKind, lawRef: string | null = null, until: Date | string | null = null, scope: string[] | null = null, db: Db = this.ctx.db): Promise<Hold> {
    if (!HOLD_KINDS.includes(kind)) throw new TypeError(`Unknown hold kind '${kind}'.`);
    const row = {
      ...stamps(this.ctx), ...principalColumns(principalRef(p)), kind, law_ref: lawRef,
      until: until === null ? null : iso(new Date(until)), scope: json(scope),
    };
    await db.insertInto('holds').values(row).execute();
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

  /** Rule 8(3): logged data is kept at least a year from processing (H-1). */
  async extendLogHold(ref: PrincipalRef, resource: string | null, until: Date, db: Db = this.ctx.db): Promise<void> {
    if (!resource) return;
    const existing = (await this.active(ref, db)).find((h) => h.kind === 'rule_8_3');
    if (!existing) {
      await this.add(ref, 'rule_8_3', 'DPDP Rules 2025, rule 8(3)', until, [resource], db);
      return;
    }
    const scope = [...new Set([...(existing.scope ?? []), resource])];
    const newUntil = existing.until && existing.until > iso(until) ? existing.until : iso(until);
    await db.updateTable('holds').set({ scope: json(scope), until: iso(new Date(newUntil)), updated_at: iso(this.ctx.clock.now()) })
      .where('id', '=', existing.id).execute();
  }

  /** Summary for responses: kind, law_ref, until. */
  describe(holds: Hold[]) {
    return holds.map((h) => ({ kind: h.kind, law_ref: h.law_ref, until: h.until }));
  }
}

export function covers(h: Hold, resource: string): boolean {
  return h.scope === null || h.scope.includes(resource);
}
