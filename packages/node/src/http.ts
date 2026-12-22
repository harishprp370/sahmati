import { randomUUID } from 'node:crypto';
import { SahmatiError } from './errors.js';
import type { DataRequest } from './records.js';
import type { RequestType } from './requests.js';
import type { Sahmati } from './sahmati.js';
import { type PrincipalLike, type PrincipalRef, principalRef } from './support.js';

/**
 * The JSON API from spec/http.md, independent of any web framework. `@sahmati/node/express`
 * and `@sahmati/next` are thin adapters around it; use it directly for another framework
 * (Fastify, Hono, Koa...): turn the framework's request into an `ApiRequest`, call `handle()`,
 * and write the `ApiResponse` back.
 */

/** A request as the API sees it. `R` is the framework's own request, passed to your callbacks. */
export interface ApiRequest<R = unknown> {
  method: string;
  /** Path below where the API is mounted: `/`, `/banner`, `/consents/marketing`... */
  path: string;
  /** Parsed JSON body (POST only); undefined when there is none. */
  body?: unknown;
  /** Whether the body was sent as `application/json`. */
  isJson: boolean;
  /** The signed-in person, or null for a guest. */
  principal: PrincipalLike | null;
  ip: string | null;
  userAgent: string | null;
  /** Came over HTTPS (directly or via a TLS-terminating proxy). */
  secure: boolean;
  cookie(name: string): string | null;
  /** The framework's request, for `rateLimit.key` and `rateLimit.limiter`. */
  raw: R;
}

export interface ApiCookie {
  name: string;
  value: string;
  httpOnly: true;
  sameSite: 'lax';
  path: '/';
  secure: boolean;
  maxAgeSeconds: number;
}

export interface ApiResponse {
  status: number;
  body: unknown;
  /** A cookie to set (the guest's visitor id). */
  cookie?: ApiCookie;
}

export type RateBucket = 'requests' | 'banner' | 'consents' | 'reads';

export interface ApiOptions<R = unknown> {
  /** Purposes shown in the privacy settings. Default: every consent-based purpose. */
  consentPurposes?: string[];
  /** Purposes in the cookie/tracking banner. Default: none (no banner). */
  bannerPurposes?: string[];
  /** Request types people can open. */
  requestTypes?: RequestType[];
  /** Recorded on requests opened through the API. Default "session". */
  identityMethod?: string;
  /** Complete access requests at once with the export. Default true. */
  instantAccess?: boolean;
  /**
   * Visitor cookie. `secure` defaults to on when the request came over HTTPS. Set `secure: true`
   * to always mark it Secure (recommended in production; review 2.20).
   */
  visitorCookie?: { name?: string; maxAgeDays?: number; secure?: boolean };
  /**
   * Rate limits per minute, per bucket: `requests` (POST /requests, per person, default 10),
   * `banner` (POST /banner, default 30), `consents` (POST /consents/:purpose, per person, default
   * 30), `reads` (GET /banner, default 120). Guests are keyed by `key(req)`, default the client IP.
   * The built-in limiter is in memory, per process; pass `limiter` to use your own (e.g.
   * Redis-backed), or `false` if you rate-limit elsewhere.
   */
  rateLimit?: {
    requests?: number; banner?: number; consents?: number; reads?: number;
    key?: (req: R) => string;
    /** Return true to refuse the request with 429. */
    limiter?: (bucket: RateBucket, key: string, max: number, req: R) => boolean | Promise<boolean>;
  } | false;
}

const ULID = /^[0-9a-hjkmnp-tv-z]{26}$/i;
/** Visitor ids are random UUIDs (v4): unguessable, unlike time-ordered ids (review 2.17). */
const VISITOR_ID = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const MAX_KEYS = 10_000;
/** Largest JSON body the API accepts. */
export const MAX_BODY_BYTES = 16 * 1024;

export interface Api<R = unknown> {
  /** Answer a request, or return null when no API route matches (let the framework 404). */
  handle(req: ApiRequest<R>): Promise<ApiResponse | null>;
}

export function createApi<R = unknown>(sahmati: Sahmati, options: ApiOptions<R> = {}): Api<R> {
  const consentPurposes = () => (options.consentPurposes ?? Object.keys(sahmati.config.purposes))
    .filter((k) => sahmati.purposes.exists(k) && sahmati.purposes.isConsentBased(k));
  const bannerPurposes = () => (options.bannerPurposes ?? [])
    .filter((k) => sahmati.purposes.exists(k) && sahmati.purposes.isConsentBased(k));
  const requestTypes = options.requestTypes ?? ['access', 'correction', 'erasure', 'grievance', 'nomination'];
  const cookieName = options.visitorCookie?.name ?? 'sahmati_visitor';
  const limits = options.rateLimit === false ? null : { requests: 10, banner: 30, consents: 30, reads: 120, ...(options.rateLimit ?? {}) };
  const hits = new Map<string, { n: number; until: number }>();

  /** Fixed one-minute windows. Expired entries are swept, then the oldest dropped: never cleared wholesale. */
  const memoryLimiter = (bucket: RateBucket, key: string, max: number): boolean => {
    const now = Date.now();
    const id = `${bucket}|${key}`;
    const h = hits.get(id);
    if (h && h.until >= now) return ++h.n > max;
    hits.delete(id);
    hits.set(id, { n: 1, until: now + 60_000 });
    if (hits.size > MAX_KEYS) {
      for (const [k, v] of hits) if (v.until < now) hits.delete(k);
      for (const k of hits.keys()) {
        if (hits.size <= MAX_KEYS) break;
        hits.delete(k);
      }
    }
    return false;
  };

  const json = (status: number, body: unknown, cookie?: ApiCookie): ApiResponse => (cookie ? { status, body, cookie } : { status, body });
  const invalid = (message: string) => json(422, { error: 'VALIDATION', message });
  const notFound = () => json(404, { error: 'NOT_FOUND' });

  /** A 429 response when over the limit, else null. `who` defaults to the guest key. */
  const limited = async (bucket: RateBucket, req: ApiRequest<R>, who?: PrincipalRef): Promise<ApiResponse | null> => {
    const max = limits?.[bucket];
    if (!limits || !max) return null;
    const key = who ? `${who.type}|${who.id}` : `ip|${limits.key ? limits.key(req.raw) : (req.ip ?? 'unknown')}`;
    const over = limits.limiter ? await limits.limiter(bucket, key, max, req.raw) : memoryLimiter(bucket, key, max);
    return over ? json(429, { error: 'TOO_MANY_REQUESTS' }) : null;
  };

  const signedIn = (req: ApiRequest<R>): PrincipalRef | null => (req.principal ? principalRef(req.principal) : null);
  const unauthenticated = () => json(401, { error: 'UNAUTHENTICATED', message: 'Please sign in.' });

  /** The signed-in person, or the guest's visitor id (with a cookie to set when it is new). */
  const visitor = (req: ApiRequest<R>): { ref: PrincipalRef; cookie?: ApiCookie } => {
    if (req.principal) return { ref: principalRef(req.principal) };
    const existing = req.cookie(cookieName);
    if (existing && VISITOR_ID.test(existing)) return { ref: { type: 'visitor', id: existing } };
    const id = randomUUID();
    return {
      ref: { type: 'visitor', id },
      cookie: {
        name: cookieName, value: id, httpOnly: true, sameSite: 'lax', path: '/',
        secure: options.visitorCookie?.secure ?? req.secure,
        maxAgeSeconds: (options.visitorCookie?.maxAgeDays ?? 365) * 86_400,
      },
    };
  };

  const summary = (r: DataRequest) => ({
    id: r.id, type: r.type, status: r.status, created_at: r.created_at, due_at: r.due_at, completed_at: r.completed_at,
    rejected_reason: r.rejected_reason,
    downloadable: r.type === 'access' && r.status === 'completed' && r.export_state === 'available',
  });

  const overview = async (ref: PrincipalRef) => {
    const isChild = await sahmati.principals.isChild(ref);
    const consents = [];
    for (const key of consentPurposes()) {
      const p = sahmati.purposes.get(key);
      consents.push({
        purpose: key, name: p.name, description: p.description || null, data_items: p.data_items,
        state: await sahmati.consents.state(ref, key), allowed: await sahmati.consents.has(ref, key),
        child_blocked: isChild && sahmati.purposes.blockedForChildren(key),
        notice_id: (await sahmati.notices.current(key))?.id ?? null,
      });
    }
    return {
      principal: ref, is_child: isChild, restricted: await sahmati.principals.isRestricted(ref),
      contact: sahmati.config.contact, consents, request_types: requestTypes,
      requests: (await sahmati.requests.forPrincipal(ref, { limit: 50 })).map(summary),   // the newest 50
    };
  };

  const bannerState = async (ref: PrincipalRef) => {
    const purposes = [];
    for (const key of bannerPurposes()) {
      const p = sahmati.purposes.get(key);
      purposes.push({
        purpose: key, name: p.name, description: p.description || null, data_items: p.data_items,
        state: await sahmati.consents.state(ref, key), notice_id: (await sahmati.notices.current(key))?.id ?? null,
      });
    }
    return { purposes, decided: purposes.length > 0 && purposes.every((p) => p.state !== 'none'), withdraw_url: sahmati.config.urls.withdraw };
  };

  const meta = (req: ApiRequest<R>, source: string) => ({ source, ip: req.ip, user_agent: req.userAgent });
  const jsonRequired = () => json(415, { error: 'VALIDATION', message: 'Send JSON (Content-Type: application/json).' });

  const routes = async (req: ApiRequest<R>): Promise<ApiResponse | null> => {
    const method = req.method.toUpperCase();
    const parts = req.path.split('/').filter(Boolean).map((p) => {
      try {
        return decodeURIComponent(p);
      } catch {
        return p;
      }
    });
    const [first, second, extra] = parts;
    if (extra !== undefined) return null;

    // GET /notice/:purpose
    if (first === 'notice' && second !== undefined && method === 'GET') {
      const notice = sahmati.purposes.exists(second) ? await sahmati.notices.current(second) : null;
      if (!notice) return notFound();
      const { id, version, locale, purpose_keys, data_items, body, published_at } = notice;
      return json(200, { id, version, locale, purpose_keys, data_items, body, published_at });
    }

    if (first === 'banner' && second === undefined) {
      if (method === 'GET') {
        const over = await limited('reads', req);
        if (over) return over;
        const v = visitor(req);
        return json(200, await bannerState(v.ref), v.cookie);
      }
      if (method === 'POST') {
        if (!req.isJson) return jsonRequired();
        const over = await limited('banner', req);
        if (over) return over;
        const { choice, purposes, notice_ids: noticeIds } = (isPlainObject(req.body) ? req.body : {}) as Record<string, unknown>;
        if (typeof choice !== 'string' || !['accept', 'reject', 'custom'].includes(choice)) return invalid('choice must be accept, reject or custom.');
        if (purposes !== undefined && !(Array.isArray(purposes) && purposes.every((p) => typeof p === 'string'))) return invalid('purposes must be a list of strings.');
        if (noticeIds !== undefined && !(isPlainObject(noticeIds) && Object.values(noticeIds).every((v) => typeof v === 'string' && ULID.test(v)))) {
          return invalid('notice_ids must map purposes to notice ids.');
        }
        const v = visitor(req);
        const offered = bannerPurposes();
        const chosen = choice === 'accept' ? offered : choice === 'reject' ? [] : offered.filter((k) => ((purposes as string[] | undefined) ?? []).includes(k));
        // All or nothing (review 2.18): checked first, then saved in one transaction.
        await sahmati.consents.recordChoices(v.ref, Object.fromEntries(offered.map((k) => [k, chosen.includes(k)])),
          { ...meta(req, 'banner'), notice_ids: noticeIds as Record<string, string> | undefined });
        return json(200, await bannerState(v.ref), v.cookie);
      }
      return null;
    }

    // GET /
    if (first === undefined && method === 'GET') {
      const ref = signedIn(req);
      return ref ? json(200, await overview(ref)) : unauthenticated();
    }

    // POST /consents/:purpose
    if (first === 'consents' && second !== undefined && method === 'POST') {
      if (!req.isJson) return jsonRequired();
      const ref = signedIn(req);
      if (!ref) return unauthenticated();
      const over = await limited('consents', req, ref);
      if (over) return over;
      if (![...consentPurposes(), ...bannerPurposes()].includes(second)) return notFound();
      const body = (isPlainObject(req.body) ? req.body : {}) as Record<string, unknown>;
      const noticeId = body.notice_id;
      if (noticeId !== undefined && noticeId !== null && !(typeof noticeId === 'string' && ULID.test(noticeId))) return invalid('notice_id must be a notice id.');
      // The notice the person was shown (review 2.9); without one, the purpose's current notice.
      if (body.action === 'grant') await sahmati.consents.grant(ref, second, { ...meta(req, 'api'), notice_id: (noticeId as string | undefined) ?? null });
      else if (body.action === 'deny') await sahmati.consents.deny(ref, second, meta(req, 'api'));
      else if (body.action === 'withdraw') await sahmati.consents.withdraw(ref, second, meta(req, 'api'));
      else return invalid('action must be grant, withdraw or deny.');
      return json(200, await overview(ref));
    }

    // GET /history
    if (first === 'history' && second === undefined && method === 'GET') {
      const ref = signedIn(req);
      if (!ref) return unauthenticated();
      return json(200, (await sahmati.consents.history(ref, undefined, undefined, 500)).map(({ id, purpose_key, action, actor, source, notice_id, at }) =>
        ({ id, purpose_key, action, actor, source, notice_id, at })));
    }

    if (first === 'requests') {
      // POST /requests
      if (second === undefined && method === 'POST') {
        if (!req.isJson) return jsonRequired();
        const ref = signedIn(req);
        if (!ref) return unauthenticated();
        const over = await limited('requests', req, ref);
        if (over) return over;
        const { type, message, nominee_name, nominee_contact } = (isPlainObject(req.body) ? req.body : {}) as Record<string, unknown>;
        if (!requestTypes.includes(type as RequestType)) return invalid('This request type is not offered.');
        const text = (v: unknown, max: number) => v === undefined || v === null || (typeof v === 'string' && v.length <= max);
        if (!text(message, 2000) || !text(nominee_name, 200) || !text(nominee_contact, 200)) return invalid('Fields are too long or not text.');
        if (type === 'nomination' && (!nominee_name || !nominee_contact)) return invalid('A nomination needs nominee_name and nominee_contact.');
        const details: Record<string, unknown> = {};
        if (message) details.message = message;
        if (nominee_name) details.name = nominee_name;
        if (nominee_contact) details.contact = nominee_contact;
        let request = await sahmati.requests.open(ref, type as RequestType, options.identityMethod ?? 'session', details);
        if (type === 'access' && options.instantAccess !== false) request = await sahmati.requests.complete(request.id);
        return json(201, summary(request));
      }
      // GET /requests/:id
      if (second !== undefined && method === 'GET') {
        const ref = signedIn(req);
        if (!ref) return unauthenticated();
        const own = await sahmati.requests.findFor(ref, second);
        if (!own) return notFound();
        const closed = own.status === 'completed' || own.status === 'rejected';
        return json(200, { ...summary(own), response: closed ? own.response : null });
      }
    }
    return null;
  };

  return {
    async handle(req) {
      try {
        const res = await routes(req);
        // Answers are personal (and vary by cookie or token): adapters send Cache-Control: no-store.
        return res;
      } catch (e) {
        if (e instanceof SahmatiError) {
          if (e.code === 'NOT_FOUND' || e.code === 'UNKNOWN_PURPOSE') return json(404, { error: 'NOT_FOUND', message: e.message });
          return json(422, { error: e.code, message: e.message });
        }
        throw e;   // a real failure: the framework's error handling (500) takes over
      }
    },
  };
}

export function isPlainObject(v: unknown): v is Record<string, unknown> {
  return typeof v === 'object' && v !== null && !Array.isArray(v);
}

/** Read one cookie from a `Cookie` header. */
export function readCookie(header: string | null | undefined, name: string): string | null {
  for (const part of (header ?? '').split(';')) {
    const [k, ...v] = part.trim().split('=');
    if (k === name) {
      try {
        return decodeURIComponent(v.join('='));
      } catch {
        return null;
      }
    }
  }
  return null;
}

/** A `Set-Cookie` header value for an `ApiCookie`. */
export function serializeCookie(c: ApiCookie): string {
  return [
    `${c.name}=${encodeURIComponent(c.value)}`, `Max-Age=${c.maxAgeSeconds}`, `Path=${c.path}`,
    'HttpOnly', 'SameSite=Lax', ...(c.secure ? ['Secure'] : []),
  ].join('; ');
}
