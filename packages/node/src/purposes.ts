import type { PurposeConfig } from './config.js';
import { type Context, insertOnce, stamps } from './context.js';
import { ErrorCode, SahmatiError } from './errors.js';
import { iso, json } from './support.js';

export interface Purpose extends Required<Omit<PurposeConfig, 'description'>> {
  key: string;
  description: string;
}

/** Purposes are declared in config (the source of truth) and synced to the table for records. */
export class Purposes {
  constructor(private ctx: Context) {}

  all(): Record<string, PurposeConfig> {
    return this.ctx.config.purposes;
  }

  exists(key: string): boolean {
    return Object.hasOwn(this.all(), key);
  }

  get(key: string): Purpose {
    const p = this.all()[key];
    if (!p) throw new SahmatiError(ErrorCode.UNKNOWN_PURPOSE, `Unknown purpose '${key}'. Declare it in the Sahmati config.`);
    return {
      key,
      legitimate_use: null,
      retention_days: null,
      child_blocked: false,
      child_exemption: null,
      active: true,
      description: '',
      ...p,
    } as Purpose;
  }

  isConsentBased(key: string): boolean {
    return this.get(key).basis === 'consent';
  }

  /** Has a Fourth Schedule exemption (Rule 12): a blank value is no exemption. */
  isChildExempt(key: string): boolean {
    return String(this.get(key).child_exemption ?? '').trim() !== '';
  }

  /** Child-blocked and not exempt (s.9(3), C-8). */
  blockedForChildren(key: string): boolean {
    return Boolean(this.get(key).child_blocked) && !this.isChildExempt(key);
  }

  /** Processors that work on this purpose (s.6(6), C-9). */
  processorsFor(key: string): string[] {
    return Object.entries(this.ctx.config.processors)
      .filter(([, p]) => (p.purposes ?? []).includes(key))
      .map(([k]) => k);
  }

  /** Write config purposes to the table; deactivate removed ones. */
  async sync(): Promise<number> {
    const db = this.ctx.db;
    const keys = Object.keys(this.all());
    for (const key of keys) {
      const p = this.get(key);
      const values = {
        name: p.name, basis: p.basis, legitimate_use: p.legitimate_use ?? null, data_items: json(p.data_items)!,
        description: p.description || null, retention_days: p.retention_days ?? null,
        child_blocked: p.child_blocked ? 1 : 0, child_exemption: p.child_exemption ?? null, active: p.active === false ? 0 : 1,
        updated_at: iso(this.ctx.clock.now()),
      };
      const existing = await db.selectFrom('purposes').select('id').where('key', '=', key).executeTakeFirst();
      // Another process may insert the same key between the read and the insert: then update.
      if (!existing && await insertOnce(db, 'purposes', { ...stamps(this.ctx), key, ...values })) continue;
      await db.updateTable('purposes').set(values).where('key', '=', key).execute();
    }
    if (keys.length) {
      await db.updateTable('purposes').set({ active: 0 }).where('key', 'not in', keys).execute();
    }
    return keys.length;
  }
}
