import type { Holds } from './holds.js';
import type { PrincipalRef } from './support.js';

export interface DataSource {
  /** Everything this source holds about the person (for access requests). */
  export?: (ref: PrincipalRef) => unknown | Promise<unknown>;
  /**
   * Erase or anonymise what isn't held. Call `isHeld(resource)` per item and skip held ones.
   * Return the resources erased (e.g. ["users/5", "orders/9"]). Throw to fail the erasure.
   */
  erase?: (ref: PrincipalRef, isHeld: (resource: string) => Promise<boolean>) => string[] | Promise<string[]>;
  /** Principal type this source belongs to (default: any). User 5 must never match Admin 5. */
  principalType?: string;
}

/**
 * Where a person's data lives, so access and erasure requests reach all of it.
 *
 *   sahmati.personalData.register('users', {
 *     export: (ref) => db.selectFrom('users').select(['name', 'email']).where('id', '=', ref.id).execute(),
 *     erase: async (ref, isHeld) => { if (await isHeld(`users/${ref.id}`)) return []; ...; return [`users/${ref.id}`]; },
 *     principalType: 'user',
 *   });
 */
export class PersonalData {
  private sources = new Map<string, DataSource>();
  private beforeErase: ((ref: PrincipalRef) => void | Promise<void>)[] = [];

  constructor(private holds: Holds) {}

  register(name: string, source: DataSource): this {
    this.sources.set(name, source);
    return this;
  }

  names(): string[] {
    return [...this.sources.keys()];
  }

  /** Runs just before erasing, e.g. to capture what processors need to identify the person. */
  onBeforeErase(fn: (ref: PrincipalRef) => void | Promise<void>): this {
    this.beforeErase.push(fn);
    return this;
  }

  async export(ref: PrincipalRef): Promise<Record<string, unknown>> {
    const out: Record<string, unknown> = {};
    for (const [name, s] of this.sources) {
      out[name] = this.matches(s, ref) && s.export ? await s.export(ref) : [];
    }
    return out;
  }

  /** Erase everything not under an active hold. Returns resources erased. */
  async erase(ref: PrincipalRef): Promise<string[]> {
    for (const fn of this.beforeErase) await fn(ref);
    const isHeld = (resource: string) => this.holds.isHeld(ref, resource);
    const done: string[] = [];
    for (const s of this.sources.values()) {
      if (!this.matches(s, ref) || !s.erase) continue;
      done.push(...((await s.erase(ref, isHeld)) ?? []));
    }
    return done;
  }

  private matches(s: DataSource, ref: PrincipalRef): boolean {
    return !s.principalType || s.principalType === ref.type;
  }
}
