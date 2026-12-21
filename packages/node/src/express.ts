import type { NextFunction, Request, RequestHandler, Response } from 'express';
import type { Sahmati } from './sahmati.js';
import type { PrincipalLike } from './support.js';

export interface ConsentGuardOptions {
  /** Who the request is for. Default: `req.user`. Return null for guests. */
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
  const who = options.principal ?? ((req: Request) => (req as Request & { user?: PrincipalLike }).user);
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
  const who = options.principal ?? ((req: Request) => (req as Request & { user?: PrincipalLike }).user);
  const gap = (options.everyMinutes ?? 60) * 60_000;
  const seen = new Map<string, number>();
  return (req, _res, next) => {
    const p = who(req);
    if (p) {
      const key = `${p.type ?? 'user'}|${p.id}`;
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
