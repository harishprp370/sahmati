import {
  type ApiOptions,
  type ApiRequest,
  createApi,
  MAX_BODY_BYTES,
  type PrincipalLike,
  principalRef,
  readCookie,
  type Sahmati,
  serializeCookie,
  cleanIp,
} from '@sahmati/node';

/**
 * Next.js (App Router) adapter for @sahmati/node. It uses only the Web `Request` and `Response`
 * that route handlers receive, so it does not import `next` itself.
 */

type Awaitable<T> = T | Promise<T>;

/** Who is signed in, from the request (e.g. your auth library's session). Return null for guests. */
export type PrincipalResolver = (req: Request) => Awaitable<PrincipalLike | null | undefined>;

/** The second argument Next passes to a route handler. `params` is a Promise from Next 15 on. */
export interface RouteContext {
  params?: Awaitable<Record<string, string | string[] | undefined>>;
}

export type RouteHandler = (req: Request, ctx?: RouteContext) => Promise<Response>;

export interface RouteHandlerOptions extends ApiOptions<Request> {
  /**
   * Who is signed in. There is no default: Next has no standard user object, so map your
   * session to a principal, e.g. `async () => { const s = await auth(); return s?.user ? { type: 'user', id: s.user.id } : null; }`.
   * Never derive the type from editable user fields (review 2.8).
   */
  principal: PrincipalResolver;
  /**
   * Where the route is mounted, used when the path can't be read from a catch-all segment.
   * Default "/api/privacy".
   */
  basePath?: string;
  /**
   * How many proxies in front of the app append to `X-Forwarded-For` (Vercel, a load balancer,
   * nginx). The client's address is read that many entries from the right, because entries to
   * the left of it were sent by the client and can be anything. Default 1. Use 0 when nothing
   * in front sets the header, so it is ignored.
   */
  trustedProxies?: number;
  /** Reads the client's IP yourself instead (for example from your platform's own header). */
  clientIp?: (req: Request) => string | null | undefined;
}

/**
 * The Sahmati JSON API (spec/http.md) as App Router route handlers. In
 * `app/api/privacy/[[...sahmati]]/route.ts`:
 *
 *   import { createRouteHandlers } from '@sahmati/next';
 *   import { sahmati } from '@/lib/sahmati';
 *
 *   export const runtime = 'nodejs';            // database drivers need Node, not the Edge runtime
 *   export const { GET, POST } = createRouteHandlers(sahmati, { principal: currentPrincipal, bannerPurposes: ['analytics'] });
 *
 * POSTs must be JSON, which a cross-site form can't send without a CORS preflight; don't add
 * credentialed CORS to this route. Guests are rate-limited by the first `X-Forwarded-For`
 * address (or `X-Real-IP`): only trust those headers behind a proxy that sets them, or pass
 * `rateLimit.key`.
 */
export function createRouteHandlers(sahmati: Awaitable<Sahmati> | (() => Awaitable<Sahmati>), options: RouteHandlerOptions): { GET: RouteHandler; POST: RouteHandler } {
  const basePath = (options.basePath ?? '/api/privacy').replace(/\/+$/, '');
  let api: ReturnType<typeof createApi<Request>> | null = null;
  const getApi = async () => {
    if (!api) {
      const instance = typeof sahmati === 'function' ? await sahmati() : await sahmati;
      api = createApi<Request>(instance, options);
    }
    return api;
  };

  const handler: RouteHandler = async (req, ctx) => {
    const url = new URL(req.url);
    const path = await subPath(url, ctx, basePath);
    const isJson = /^application\/json\b/i.test(req.headers.get('content-type') ?? '');

    let body: unknown;
    if (req.method.toUpperCase() === 'POST' && isJson) {
      const read = await readJson(req);
      if (read.error) return respond(read.error === 'too_large' ? 413 : 400, { error: 'VALIDATION', message: read.error === 'too_large' ? 'Body is too large.' : 'Body is not valid JSON.' });
      body = read.value;
    }

    const apiReq: ApiRequest<Request> = {
      method: req.method,
      path,
      body,
      isJson,
      principal: (await options.principal(req)) ?? null,
      ip: options.clientIp ? cleanIp(options.clientIp(req)) : clientIp(req, options.trustedProxies ?? 1),
      userAgent: req.headers.get('user-agent'),
      secure: url.protocol === 'https:' || /^https\b/i.test(req.headers.get('x-forwarded-proto') ?? ''),
      cookie: (name) => readCookie(req.headers.get('cookie'), name),
      raw: req,
    };

    const out = await (await getApi()).handle(apiReq);
    if (!out) return respond(404, { error: 'NOT_FOUND' });
    return respond(out.status, out.body, out.cookie ? serializeCookie(out.cookie) : undefined);
  };

  return { GET: handler, POST: handler };
}

export interface ConsentGuardOptions {
  /** Who the request is for. */
  principal: PrincipalResolver;
  /** What to answer when consent is missing. Default: 403 JSON with the withdraw URL. */
  onDenied?: (req: Request, purpose: string) => Awaitable<Response>;
}

/**
 * Only run a route handler when the person may be processed for this purpose now (C-4, R-2, C-8).
 *
 *   export const POST = withConsent(sahmati, 'marketing', async (req) => { ... }, { principal: currentPrincipal });
 */
export function withConsent<C = unknown>(
  sahmati: Awaitable<Sahmati> | (() => Awaitable<Sahmati>),
  purpose: string,
  handler: (req: Request, ctx: C) => Awaitable<Response>,
  options: ConsentGuardOptions,
): (req: Request, ctx: C) => Promise<Response> {
  return async (req, ctx) => {
    const instance = typeof sahmati === 'function' ? await sahmati() : await sahmati;
    const who = await options.principal(req);
    if (who && await instance.consents.has(who, purpose)) return handler(req, ctx);
    if (options.onDenied) return options.onDenied(req, purpose);
    return respond(403, { error: 'CONSENT_REQUIRED', purpose, withdraw_url: instance.config.urls.withdraw });
  };
}

/**
 * For server components and server actions: may this person be processed for the purpose now?
 * A guest (null) never may. Same rules as `sahmati.consents.has()`.
 *
 *   if (!(await hasConsent(sahmati, await currentPrincipal(), 'marketing'))) redirect('/privacy');
 */
export async function hasConsent(sahmati: Awaitable<Sahmati>, principal: PrincipalLike | null | undefined, purpose: string): Promise<boolean> {
  if (!principal) return false;
  return (await sahmati).consents.has(principal, purpose);
}

const seen = new Map<string, number>();

/**
 * Record activity so inactivity erasure (Third Schedule) counts from the last visit. Call it from
 * a layout, a route handler or a server action; it writes at most once per `everyMinutes` per
 * person in this process, and never throws (a failed write is retried on the next call).
 */
export async function trackActivity(sahmati: Awaitable<Sahmati>, principal: PrincipalLike | null | undefined, options: { everyMinutes?: number } = {}): Promise<void> {
  if (!principal) return;
  const ref = principalRef(principal);
  const key = `${ref.type}|${String(ref.id)}`;
  const gap = (options.everyMinutes ?? 60) * 60_000;
  if (Date.now() - (seen.get(key) ?? 0) <= gap) return;
  seen.set(key, Date.now());
  if (seen.size > 10_000) seen.clear();
  try {
    await (await sahmati).principals.touch(principal);
  } catch {
    seen.delete(key);
  }
}

/**
 * One Sahmati instance per server process, kept across Next's hot reloads in development (which
 * would otherwise create a new instance, and database pool, on every edit). `migrate()` runs once.
 *
 *   export const sahmati = sahmatiSingleton(() => createSahmati({ db, config }));
 */
export function sahmatiSingleton(create: () => Sahmati, options: { key?: string; migrate?: boolean } = {}): Promise<Sahmati> {
  const store = globalThis as typeof globalThis & { __sahmati?: Map<string, Promise<Sahmati>> };
  store.__sahmati ??= new Map();
  const key = options.key ?? 'default';
  let ready = store.__sahmati.get(key);
  if (!ready) {
    ready = (async () => {
      const instance = create();
      if (options.migrate !== false) await instance.migrate();
      return instance;
    })();
    ready.catch(() => store.__sahmati?.delete(key));   // let the next request try again
    store.__sahmati.set(key, ready);
  }
  return ready;
}

// ---------------------------------------------------------------------------

function respond(status: number, body: unknown, setCookie?: string): Response {
  const headers = new Headers({ 'content-type': 'application/json; charset=utf-8', 'cache-control': 'no-store' });
  if (setCookie) headers.append('set-cookie', setCookie);
  return new Response(JSON.stringify(body), { status, headers });
}

/** The path below the mount point: from the catch-all segment when there is one, else the URL. */
async function subPath(url: URL, ctx: RouteContext | undefined, basePath: string): Promise<string> {
  const params = ctx?.params ? await ctx.params : undefined;
  if (params) {
    const values = Object.values(params);
    const catchAll = values.find((v): v is string[] => Array.isArray(v));
    if (catchAll) return '/' + catchAll.map((s) => encodeURIComponent(s)).join('/');
    if (values.length > 0 && values.every((v) => v === undefined)) return '/';   // optional catch-all, empty
  }
  let path = url.pathname;
  if (basePath && (path === basePath || path.startsWith(basePath + '/'))) path = path.slice(basePath.length);
  return path || '/';
}

async function readJson(req: Request): Promise<{ value?: unknown; error?: 'too_large' | 'invalid' }> {
  const declared = Number(req.headers.get('content-length') ?? '0');
  if (declared > MAX_BODY_BYTES) return { error: 'too_large' };
  if (!req.body) return { value: undefined };
  const reader = req.body.getReader();
  const chunks: Uint8Array[] = [];
  let size = 0;
  for (;;) {
    const { done, value } = await reader.read();
    if (done) break;
    size += value.byteLength;
    if (size > MAX_BODY_BYTES) {
      await reader.cancel();
      return { error: 'too_large' };
    }
    chunks.push(value);
  }
  const text = new TextDecoder().decode(Buffer.concat(chunks));
  if (text.trim() === '') return { value: undefined };
  try {
    return { value: JSON.parse(text) };
  } catch {
    return { error: 'invalid' };
  }
}

/**
 * The client's address as the nearest trusted proxy saw it: `trusted` entries from the right of
 * X-Forwarded-For (proxies append), else X-Real-IP. Only a valid IP is returned, so a forged
 * header can't fill the consent ledger with junk or overflow its column.
 */
export function clientIp(req: Request, trusted = 1): string | null {
  if (trusted <= 0) return null;
  const forwarded = req.headers.get('x-forwarded-for');
  if (forwarded) {
    const hops = forwarded.split(',').map((h) => h.trim()).filter(Boolean);
    return cleanIp(hops[Math.max(0, hops.length - trusted)]);
  }
  return cleanIp(req.headers.get('x-real-ip'));
}
