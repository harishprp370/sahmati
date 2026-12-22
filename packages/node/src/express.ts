import express, { type NextFunction, type Request, type RequestHandler, type Response, type Router } from 'express';
import { type ApiOptions, createApi, MAX_BODY_BYTES, readCookie } from './http.js';
import type { Sahmati } from './sahmati.js';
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
// JSON API for front ends and @sahmati/widgets (spec/http.md). The routes live in ./http.ts.

export type { RateBucket } from './http.js';

export interface RouterOptions extends ApiOptions<Request> {
  /** Who is signed in. Default: `defaultPrincipal` (`{ type: 'user', id: req.user.id }`). Return null for guests. */
  principal?: (req: Request) => PrincipalLike | null | undefined;
}

/**
 * Mount the API:  app.use('/api/privacy', sahmatiRouter(sahmati, { bannerPurposes: ['analytics'] }));
 *
 * POSTs must be `Content-Type: application/json`, which a cross-site form can't send without a
 * CORS preflight. Don't enable credentialed CORS on this path. Guests are rate-limited by
 * `req.ip`: behind a proxy, set Express's `trust proxy`, or every visitor shares one bucket.
 */
export function sahmatiRouter(sahmati: Sahmati, options: RouterOptions = {}): Router {
  const router = express.Router();
  const who = options.principal ?? defaultPrincipal;
  const api = createApi<Request>(sahmati, options);

  router.use(express.json({ limit: MAX_BODY_BYTES }));
  // Answers are personal (and vary by cookie or token): never let a browser or proxy cache them.
  router.use((_req, res, next) => {
    res.set('Cache-Control', 'no-store');
    next();
  });
  router.use((req, res, next) => {
    api.handle({
      method: req.method,
      path: req.path,
      body: req.body,
      isJson: Boolean(req.is('application/json')),
      principal: who(req) ?? null,
      ip: req.ip ?? null,
      userAgent: req.get('user-agent') ?? null,
      secure: req.secure || /^https\b/i.test(req.get('x-forwarded-proto') ?? ''),
      cookie: (name) => readCookie(req.headers.cookie, name),
      raw: req,
    }).then((out) => {
      if (!out) return next();
      if (out.cookie) {
        const c = out.cookie;
        res.cookie(c.name, c.value, { httpOnly: c.httpOnly, sameSite: c.sameSite, path: c.path, secure: c.secure, maxAge: c.maxAgeSeconds * 1000 });
      }
      res.status(out.status).json(out.body);
    }, next);
  });

  return router;
}
