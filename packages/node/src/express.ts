import express, { type NextFunction, type Request, type RequestHandler, type Response, type Router } from 'express';
import { SahmatiError } from './errors.js';
import type { DataRequest } from './records.js';
import type { RequestType } from './requests.js';
import type { Sahmati } from './sahmati.js';
import { randomUUID } from 'node:crypto';
import { type PrincipalLike, type PrincipalRef, principalRef } from './support.js';

/**
 * The default principal for a request: `{ type: 'user', id: req.user.id }`, or null without a
 * signed-in user. Only the id is read, never other fields of the user object (a `type` field such
 * as 'customer' or 'premium' must not change who the person is, review 2.8). Pass `principal` to
 * map users yourself, e.g. `(req) => req.user && { type: 'admin', id: req.user.adminId }`.
 */
export function defaultPrincipal(req: Request): PrincipalRef | null {
  const user = (req as Request & { user?: { id?: unknown } | null }).user;
  const id = user?.id;
  return id === undefined || id === null || id === '' ? null : { type: 'user', id: String(id) };
}

export interface ConsentGuardOptions {
  /** Who the request is for. Default: `defaultPrincipal` (`{ type: 'user', id: req.user.id }`). Return null for guests. */
  principal?: (req: Request) => PrincipalLike | null | undefined;
  /** What to do when consent is missing. Default: 403 JSON. */
  onDenied?: (req: Request, res: Response, purpose: string) => void;
}

/**
 * Only continue if the person may be processed for this purpose now (C-4, R-2, C-8).
 *
 *   app.post('/newsletter', requireConsent(sahmati, 'marketing'), handler);
 */
export function requireConsent(sahmati: Sahmati, purpose: string, options: ConsentGuardOptions = {}): RequestHandler {
  const who = options.principal ?? defaultPrincipal;
  const denied = options.onDenied ?? ((_req: Request, res: Response, p: string) => {
    res.status(403).json({ error: 'CONSENT_REQUIRED', purpose: p, withdraw_url: sahmati.config.urls.withdraw });
  });
  return (req: Request, res: Response, next: NextFunction) => {
    const principal = who(req);
    if (!principal) return denied(req, res, purpose);
    sahmati.consents.has(principal, purpose).then(
      (ok) => (ok ? next() : denied(req, res, purpose)),
      next,
    );
  };
}

/**
 * Record activity so inactivity erasure (Third Schedule) counts from the last visit.
 * Writes at most once per `everyMinutes` per person in this process.
 */
export function trackActivity(sahmati: Sahmati, options: { principal?: ConsentGuardOptions['principal']; everyMinutes?: number } = {}): RequestHandler {
  const who = options.principal ?? defaultPrincipal;
  const gap = (options.everyMinutes ?? 60) * 60_000;
  const seen = new Map<string, number>();
  return (req, _res, next) => {
    const p = who(req);
    if (p) {
      const ref = principalRef(p);
      const key = `${ref.type}|${ref.id}`;
      const last = seen.get(key) ?? 0;
      if (Date.now() - last > gap) {
        seen.set(key, Date.now());
        if (seen.size > 10_000) seen.clear();
        sahmati.principals.touch(p).catch(() => seen.delete(key));
      }
    }
    next();
  };
}

// ---------------------------------------------------------------------------
// JSON API for front ends and @sahmati/widgets (spec/http.md).

export interface RouterOptions {
  /** Who is signed in. Default: `defaultPrincipal` (`{ type: 'user', id: req.user.id }`). Return null for guests. */
  principal?: (req: Request) => PrincipalLike | null | undefined;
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
   * Visitor cookie. `secure` defaults to on when the request came over HTTPS: `req.secure`, or an
   * `X-Forwarded-Proto: https` header from a TLS-terminating proxy. Set `secure: true` to always
   * mark it Secure (recommended in production; review 2.20).
   */
  visitorCookie?: { name?: string; maxAgeDays?: number; secure?: boolean };
  /**
   * Rate limits per minute, per bucket: `requests` (POST /requests, per person, default 10),
   * `banner` (POST /banner, default 30), `consents` (POST /consents/:purpose, per person, default
   * 30), `reads` (GET /banner, default 120). Guests are keyed by `key(req)`, default `req.ip`:
   * behind a proxy, set Express's `trust proxy` or every visitor shares one bucket. The built-in
   * limiter is in memory, per process; pass `limiter` to use your own (e.g. Redis-backed), or
   * `false` if you rate-limit elsewhere.
   */
  rateLimit?: {
    requests?: number; banner?: number; consents?: number; reads?: number;
    key?: (req: Request) => string;
    /** Return true to refuse the request with 429. */
    limiter?: (bucket: RateBucket, key: string, max: number, req: Request) => boolean | Promise<boolean>;
  } | false;
}

export type RateBucket = 'requests' | 'banner' | 'consents' | 'reads';

const ULID = /^[0-9a-hjkmnp-tv-z]{26}$/i;
/** Visitor ids are random UUIDs (v4): unguessable, unlike time-ordered ids (review 2.17). */
const VISITOR_ID = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const MAX_KEYS = 10_000;

/**
 * Mount the API:  app.use('/api/privacy', sahmatiRouter(sahmati, { bannerPurposes: ['analytics'] }));
 *
 * POSTs must be `Content-Type: application/json`, which a cross-site form can't send without a
 * CORS preflight. Don't enable credentialed CORS on this path.
 */
export function sahmatiRouter(sahmati: Sahmati, options: RouterOptions = {}): Router {
  const router = express.Router();
  const who = options.principal ?? defaultPrincipal;
  const consentPurposes = () => (options.consentPurposes ?? Object.keys(sahmati.config.purposes))
    .filter((k) => sahmati.purposes.exists(k) && sahmati.purposes.isConsentBased(k));
  const bannerPurposes = () => (options.bannerPurposes ?? [])
    .filter((k) => sahmati.purposes.exists(k) && sahmati.purposes.isConsentBased(k));
  const requestTypes = options.requestTypes ?? ['access', 'correction', 'erasure', 'grievance', 'nomination'];
  const cookieName = options.visitorCookie?.name ?? 'sahmati_visitor';
  const limits = options.rateLimit === false ? null : { requests: 10, banner: 30, consents: 30, reads: 120, ...(options.rateLimit ?? {}) };
  const keyOf = limits?.key ?? ((req: Request) => req.ip ?? 'unknown');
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

  /** Answers 429 and returns true when over the limit. `who` defaults to the guest key. */
  const limited = async (bucket: RateBucket, req: Request, res: Response, who?: PrincipalRef): Promise<boolean> => {
    const max = limits?.[bucket];
    if (!limits || !max) return false;
    const key = who ? `${who.type}|${who.id}` : `ip|${keyOf(req)}`;
    const over = limits.limiter ? await limits.limiter(bucket, key, max, req) : memoryLimiter(bucket, key, max);
    if (over) res.status(429).json({ error: 'TOO_MANY_REQUESTS' });
    return over;
  };

  const handle = (fn: (req: Request, res: Response) => Promise<unknown>): RequestHandler =>
    (req, res, next) => {
      fn(req, res).catch((e) => {
        if (e instanceof SahmatiError) {
          if (e.code === 'NOT_FOUND' || e.code === 'UNKNOWN_PURPOSE') return void res.status(404).json({ error: 'NOT_FOUND', message: e.message });
          return void res.status(422).json({ error: e.code, message: e.message });
        }
        next(e);
      });
    };

  const signedIn = (req: Request, res: Response): PrincipalRef | null => {
    const p = who(req);
    if (!p) {
      res.status(401).json({ error: 'UNAUTHENTICATED', message: 'Please sign in.' });
      return null;
    }
    return principalRef(p);
  };

  const visitor = (req: Request, res: Response): PrincipalRef => {
    const p = who(req);
    if (p) return principalRef(p);
    let id = readCookie(req, cookieName);
    if (!id || !VISITOR_ID.test(id)) {
      id = randomUUID();
      res.cookie(cookieName, id, {
        httpOnly: true, sameSite: 'lax', path: '/',
        secure: options.visitorCookie?.secure ?? (req.secure || /^https\b/i.test(req.get('x-forwarded-proto') ?? '')),
        maxAge: (options.visitorCookie?.maxAgeDays ?? 365) * 86_400_000,
      });
    }
    return { type: 'visitor', id };
  };

  const jsonOnly: RequestHandler = (req, res, next) => {
    if (!req.is('application/json')) return void res.status(415).json({ error: 'VALIDATION', message: 'Send JSON (Content-Type: application/json).' });
    next();
  };

  const invalid = (res: Response, message: string) => void res.status(422).json({ error: 'VALIDATION', message });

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

  const meta = (req: Request, source: string) => ({ source, ip: req.ip ?? null, user_agent: req.get('user-agent') ?? null });

  router.use(express.json({ limit: '16kb' }));
  // Answers are personal (and vary by cookie or token): never let a browser or proxy cache them.
  router.use((_req, res, next) => {
    res.set('Cache-Control', 'no-store');
    next();
  });

  router.get('/notice/:purpose', handle(async (req, res) => {
    const notice = sahmati.purposes.exists(String(req.params.purpose)) ? await sahmati.notices.current(String(req.params.purpose)) : null;
    if (!notice) return void res.status(404).json({ error: 'NOT_FOUND' });
    const { id, version, locale, purpose_keys, data_items, body, published_at } = notice;
    res.json({ id, version, locale, purpose_keys, data_items, body, published_at });
  }));

  router.get('/banner', handle(async (req, res) => {
    if (await limited('reads', req, res)) return;
    res.json(await bannerState(visitor(req, res)));
  }));

  router.post('/banner', jsonOnly, handle(async (req, res) => {
    if (await limited('banner', req, res)) return;
    const { choice, purposes, notice_ids: noticeIds } = req.body ?? {};
    if (!['accept', 'reject', 'custom'].includes(choice)) return invalid(res, 'choice must be accept, reject or custom.');
    if (purposes !== undefined && !(Array.isArray(purposes) && purposes.every((p) => typeof p === 'string'))) return invalid(res, 'purposes must be a list of strings.');
    if (noticeIds !== undefined && !(isPlainObject(noticeIds) && Object.values(noticeIds).every((v) => typeof v === 'string' && ULID.test(v)))) {
      return invalid(res, 'notice_ids must map purposes to notice ids.');
    }
    const ref = visitor(req, res);
    const offered = bannerPurposes();
    const chosen = choice === 'accept' ? offered : choice === 'reject' ? [] : offered.filter((k) => (purposes as string[] ?? []).includes(k));
    // All or nothing (review 2.18): checked first, then saved in one transaction.
    await sahmati.consents.recordChoices(ref, Object.fromEntries(offered.map((k) => [k, chosen.includes(k)])),
      { ...meta(req, 'banner'), notice_ids: noticeIds as Record<string, string> | undefined });
    res.json(await bannerState(ref));
  }));

  router.get('/', handle(async (req, res) => {
    const ref = signedIn(req, res);
    if (ref) res.json(await overview(ref));
  }));

  router.post('/consents/:purpose', jsonOnly, handle(async (req, res) => {
    const ref = signedIn(req, res);
    if (!ref) return;
    if (await limited('consents', req, res, ref)) return;
    const purpose = String(req.params.purpose);
    if (![...consentPurposes(), ...bannerPurposes()].includes(purpose)) return void res.status(404).json({ error: 'NOT_FOUND' });
    const action = req.body?.action;
    const noticeId = req.body?.notice_id;
    if (noticeId !== undefined && noticeId !== null && !(typeof noticeId === 'string' && ULID.test(noticeId))) return invalid(res, 'notice_id must be a notice id.');
    // The notice the person was shown (review 2.9); without one, the purpose's current notice.
    if (action === 'grant') await sahmati.consents.grant(ref, purpose, { ...meta(req, 'api'), notice_id: noticeId ?? null });
    else if (action === 'deny') await sahmati.consents.deny(ref, purpose, meta(req, 'api'));
    else if (action === 'withdraw') await sahmati.consents.withdraw(ref, purpose, meta(req, 'api'));
    else return invalid(res, 'action must be grant, withdraw or deny.');
    res.json(await overview(ref));
  }));

  router.get('/history', handle(async (req, res) => {
    const ref = signedIn(req, res);
    if (!ref) return;
    res.json((await sahmati.consents.history(ref, undefined, undefined, 500)).map(({ id, purpose_key, action, actor, source, notice_id, at }) =>
      ({ id, purpose_key, action, actor, source, notice_id, at })));
  }));

  router.post('/requests', jsonOnly, handle(async (req, res) => {
    const ref = signedIn(req, res);
    if (!ref) return;
    if (await limited('requests', req, res, ref)) return;
    const { type, message, nominee_name, nominee_contact } = req.body ?? {};
    if (!requestTypes.includes(type)) return invalid(res, 'This request type is not offered.');
    const text = (v: unknown, max: number) => v === undefined || v === null || (typeof v === 'string' && v.length <= max);
    if (!text(message, 2000) || !text(nominee_name, 200) || !text(nominee_contact, 200)) return invalid(res, 'Fields are too long or not text.');
    if (type === 'nomination' && (!nominee_name || !nominee_contact)) return invalid(res, 'A nomination needs nominee_name and nominee_contact.');
    const details: Record<string, unknown> = {};
    if (message) details.message = message;
    if (nominee_name) details.name = nominee_name;
    if (nominee_contact) details.contact = nominee_contact;
    let request = await sahmati.requests.open(ref, type, options.identityMethod ?? 'session', details);
    if (type === 'access' && options.instantAccess !== false) request = await sahmati.requests.complete(request.id);
    res.status(201).json(summary(request));
  }));

  router.get('/requests/:id', handle(async (req, res) => {
    const ref = signedIn(req, res);
    if (!ref) return;
    const own = await sahmati.requests.findFor(ref, String(req.params.id));
    if (!own) return void res.status(404).json({ error: 'NOT_FOUND' });
    const closed = own.status === 'completed' || own.status === 'rejected';
    res.json({ ...summary(own), response: closed ? own.response : null });
  }));

  return router;
}

function isPlainObject(v: unknown): v is Record<string, unknown> {
  return typeof v === 'object' && v !== null && !Array.isArray(v);
}

function readCookie(req: Request, name: string): string | null {
  for (const part of (req.headers.cookie ?? '').split(';')) {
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
