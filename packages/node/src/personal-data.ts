import { createHash } from 'node:crypto';
import { type Context, insertOnce, stamps } from './context.js';
import type { Holds } from './holds.js';
import { iso, type PrincipalRef, principalColumns } from './support.js';

export interface DataSource {
  /** Everything this source holds about the person (for access requests). */
  export?: (ref: PrincipalRef) => unknown | Promise<unknown>;
  /**
   * Erase or anonymise the person's data. Call `skip(resource)` for each item and leave it alone
   * when it returns true (held, or already erased). Return the resources erased
   * (e.g. ["users/5", "orders/9"]). Throw to fail; this must be safe to run again after a failure.
   */
  erase?: (ref: PrincipalRef, skip: (resource: string) => Promise<boolean>) => string[] | Promise<string[]>;
  /** Principal type this source belongs to (default: any). User 5 must never match Admin 5. */
  principalType?: string;
}

const hash = (resource: string) => createHash('sha256').update(resource).digest('hex');

/**
 * Where a person's data lives, so access and erasure requests reach all of it.
 *
 *   sahmati.personalData.register('users', {
 *     export: (ref) => db.selectFrom('users').select(['name', 'email']).where('id', '=', ref.id).execute(),
 *     erase: async (ref, skip) => { if (await skip(`users/${ref.id}`)) return []; ...; return [`users/${ref.id}`]; },
 *     principalType: 'user',
 *   });
 */
export class PersonalData {
  private sources = new Map<string, DataSource>();
  private beforeErase: ((ref: PrincipalRef) => void | Promise<void>)[] = [];

  constructor(private ctx: Context, private holds: Holds) {}

  register(name: string, source: DataSource): this {
    this.sources.set(name, source);
    return this;
  }

  names(): string[] {
    return [...this.sources.keys()];
  }

  /**
   * Runs once before a person's first erasure, e.g. to note what processors need to find them.
   * Not run again for later erasures of released items (processors were already told).
   */
  onBeforeErase(fn: (ref: PrincipalRef) => void | Promise<void>): this {
    this.beforeErase.push(fn);
    return this;
  }

  /** Run the onBeforeErase hooks (used by the request and retention flows). */
  async runBeforeErase(ref: PrincipalRef): Promise<void> {
    for (const fn of this.beforeErase) await fn(ref);
  }

  async export(ref: PrincipalRef): Promise<Record<string, unknown>> {
    const out: Record<string, unknown> = {};
    for (const [name, s] of this.sources) {
      out[name] = this.matches(s, ref) && s.export ? await s.export(ref) : [];
    }
    return out;
  }

  /** Erase everything not held and not erased before (H-6). Throws on the first failing source. */
  async erase(ref: PrincipalRef, requestId: string | null = null): Promise<string[]> {
    const done: string[] = [];
    for (const name of this.names()) done.push(...(await this.eraseSource(name, ref, requestId)));
    return done;
  }

  /**
   * Run one source. Held and already-erased resources are skipped; each resource erased is
   * recorded, so it is never erased or reported again. Safe to retry after a failure.
   */
  async eraseSource(name: string, ref: PrincipalRef, requestId: string | null = null): Promise<string[]> {
    const source = this.sources.get(name);
    if (!source) throw new TypeError(`Unknown personal data source '${name}'.`);
    if (!this.matches(source, ref) || !source.erase) return [];

    const erased = new Set((await this.ctx.db.selectFrom('erasures').select('resource_hash')
      .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id).execute()).map((r) => r.resource_hash));
    const skip = async (resource: string) => erased.has(hash(resource)) || (await this.holds.isHeld(ref, resource));

    const fresh: string[] = [];
    for (const resource of (await source.erase(ref, skip)) ?? []) {
      const row = {
        ...stamps(this.ctx), ...principalColumns(ref), source: name, resource: String(resource),
        resource_hash: hash(String(resource)), request_id: requestId, erased_at: iso(this.ctx.clock.now()),
      };
      if (await insertOnce(this.ctx.db, 'erasures', row)) fresh.push(String(resource));
    }
    return fresh;
  }

  async hasErased(ref: PrincipalRef): Promise<boolean> {
    return Boolean(await this.ctx.db.selectFrom('erasures').select('id')
      .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id).executeTakeFirst());
  }

  private matches(s: DataSource, ref: PrincipalRef): boolean {
    return !s.principalType || s.principalType === ref.type;
  }
}
