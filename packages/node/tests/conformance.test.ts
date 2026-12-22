import { readdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { deepMerge } from '../src/config.js';
import { createSahmati, type PrincipalRef, SahmatiError, type SahmatiEvent } from '../src/index.js';
import { sqliteDb } from './sqlite.js';

const dir = fileURLToPath(new URL('../../../spec/conformance/', import.meta.url));
const base = JSON.parse(readFileSync(dir + 'base.json', 'utf8'));
const cases = readdirSync(dir + 'cases').filter((f) => f.endsWith('.json'))
  .map((f) => JSON.parse(readFileSync(`${dir}cases/${f}`, 'utf8')));

type Result = { ok: boolean; error?: string; data?: any; events: SahmatiEvent[]; [k: string]: unknown };

async function runCase(c: any): Promise<void> {
  let now = new Date('2027-01-01T00:00:00Z');
  const config = deepMerge(base.config ?? base, c.config ?? {});
  const s = createSahmati({ db: sqliteDb(), config, clock: { now: () => now }, encryptionKey: 'test-key', skipValidation: true });
  await s.migrate();
  // The spec's test data source (spec/conformance/README.md): resources added with data.add,
  // for principal type "user" only; erase removes the ones not skipped.
  const records = new Map<string, Set<string>>();
  const held = (r: PrincipalRef) => records.get(`${r.type}:${r.id}`) ?? new Set<string>();
  s.personalData.register('records', {
    principalType: 'user',
    export: (r) => [...held(r)],
    erase: async (r, skip) => {
      const out: string[] = [];
      for (const resource of [...held(r)]) {
        if (await skip(resource)) continue;
        held(r).delete(resource);
        out.push(resource);
      }
      return out;
    },
  });
  let captured: SahmatiEvent[] = [];
  s.on('*', (e) => void captured.push(e));
  const saved: Record<string, any> = {};

  const ref = (p: string | PrincipalRef): PrincipalRef => (typeof p === 'string' ? { type: 'user', id: p } : p);
  const resolve = (v: any): any => {
    if (Array.isArray(v)) return v.map(resolve);
    if (v && typeof v === 'object') return Object.fromEntries(Object.entries(v).map(([k, x]) => [k, resolve(x)]));
    const m = typeof v === 'string' ? /^\$(\w+)\.(\w+)$/.exec(v) : null;
    return m ? (saved[m[1]!]?.[m[2]!] ?? v) : v;
  };
  const pick = (a: any, keys: string[]) => Object.fromEntries(keys.filter((k) => k in a).map((k) => [k, a[k]]));

  const execute = async (op: string, a: any): Promise<Result> => {
    let data: any;
    try {
      switch (op) {
        case 'clock.set': now = new Date(a.at); break;
        case 'clock.advance': now = new Date(now.getTime() + ((a.hours ?? 0) + (a.days ?? 0) * 24) * 3_600_000); break;
        case 'principal.set': data = await s.principals.set(ref(a.principal), pick(a, ['is_child', 'last_activity_at'])); break;
        case 'principal.touch': data = await s.principals.touch(ref(a.principal)); break;
        case 'data.add': {
          const r = ref(a.principal);
          records.set(`${r.type}:${r.id}`, held(r).add(a.resource));
          data = null;
          break;
        }
        case 'notice.publish': data = await s.notices.publish(a.purpose_keys, a.overrides ?? {}); break;
        case 'consent.grant': data = await s.consents.grant(ref(a.principal), a.purpose, pick(a, ['actor', 'actor_ref', 'notice_id', 'source'])); break;
        case 'consent.deny': data = await s.consents.deny(ref(a.principal), a.purpose, pick(a, ['actor', 'actor_ref', 'notice_id', 'source'])); break;
        case 'consent.withdraw': data = await s.consents.withdraw(ref(a.principal), a.purpose); break;
        case 'consent.has': data = { value: await s.consents.has(ref(a.principal), a.purpose) }; break;
        case 'consent.state': data = { value: await s.consents.state(ref(a.principal), a.purpose) }; break;
        case 'guardian.add': data = await s.principals.addGuardian(ref(a.principal), ref(a.guardian), a.kind, a.verification_method, Boolean(a.verified)); break;
        case 'request.open': data = await s.requests.open(ref(a.principal), a.type, a.identity_method, a.details ?? {}); break;
        case 'request.complete': data = await s.requests.complete(a.request); break;
        case 'request.reject': data = await s.requests.reject(a.request, a.reason ?? null); break;
        case 'log.process': data = await s.log(ref(a.principal), a.action, a.purpose ?? null, a.resource ?? null); break;
        case 'hold.add': data = await s.holds.add(ref(a.principal), a.kind, a.law_ref ?? null, a.until ?? null); break;
        case 'hold.release': data = await s.holds.release(a.hold); break;
        case 'jobs.deadlines': data = await s.checkDeadlines(); break;
        case 'jobs.retention': data = await s.retention.run(); break;
        case 'breach.record': data = await s.breaches.record(a); break;
        case 'breach.report': data = await s.breaches.markReported(a.breach); break;
        case 'breach.close': data = await s.breaches.close(a.breach); break;
        case 'config.validate': {
          const errors = s.validateConfig();
          if (errors.length) throw new SahmatiError('INVALID_CONFIG', errors.join(' '));
          data = null;
          break;
        }
        default: throw new Error(`Unsupported op ${op}`);
      }
    } catch (e) {
      if (e instanceof SahmatiError) return { ok: false, error: e.code, events: captured };
      throw e;
    }
    const r: Result = { ok: true, data, events: captured };
    if (op.startsWith('consent.') && !['consent.has', 'consent.state'].includes(op)) r.record = data;
    if (op === 'consent.has' || op === 'consent.state') r.value = data.value;
    if (op.startsWith('breach.')) r.breach = data;
    if (op.startsWith('request.')) {
      r.request = data;
      r.holds = data?.response?.holds ?? [];
    }
    return r;
  };

  const partial = (want: any, got: any, where: string): void => {
    if (want !== null && typeof want === 'object' && !Array.isArray(want)) {
      expect(got, where).toBeTypeOf('object');
      for (const [k, v] of Object.entries(want)) {
        expect(got, `${where}: missing '${k}'`).toHaveProperty([k]);
        partial(v, got[k], `${where}.${k}`);
      }
    } else if (Array.isArray(want) && want.length && typeof want[0] === 'object') {
      expect(got, `${where}: count`).toHaveLength(want.length);
      want.forEach((w, i) => partial(w, got[i], `${where}[${i}]`));
    } else {
      expect(got, where).toEqual(want);
    }
  };

  for (const [i, step] of c.steps.entries()) {
    captured = [];
    const result = await execute(step.op, resolve(step.args ?? {}));
    if (step.save) saved[step.save] = result.data ?? {};
    if (!('expect' in step)) continue;
    const where = `${c.id} step ${i} (${step.op})`;
    for (const [key, want] of Object.entries(resolve(step.expect) as Record<string, any>)) {
      if (key === 'ok') expect(result.ok, `${where}: ok (${result.error})`).toBe(want);
      else if (key === 'error') expect(result.error, `${where}: error`).toBe(want);
      else if (key === 'value') expect(result.value, `${where}: value`).toEqual(want);
      else if (key === 'record' && want === null) expect(result.record ?? null, `${where}: record`).toBeNull();
      else if (key === 'events') {
        expect(result.events.map((e) => e.event), `${where}: events`).toHaveLength(want.length);
        want.forEach((w: any, j: number) => (typeof w === 'string'
          ? expect(result.events[j]!.event, `${where}: event ${j}`).toBe(w)
          : partial(w, result.events[j], `${where}: event ${j}`)));
      } else if (['record', 'request', 'breach'].includes(key)) partial(want, result[key], `${where}: ${key}`);
      else if (key === 'holds') partial(want, result.holds, `${where}: holds`);
      else throw new Error(`${where}: unknown expectation '${key}'`);
    }
  }
}

describe('spec conformance', () => {
  it('finds the cases', () => expect(cases.length).toBeGreaterThanOrEqual(23));
  for (const c of cases) it(`${c.id}: ${c.title}`, () => runCase(c));
});
