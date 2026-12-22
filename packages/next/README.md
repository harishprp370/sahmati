# @sahmati/next

[Sahmati](../../README.md) for Next.js (App Router): the privacy API as route handlers, consent checks for route handlers, server components and server actions, and activity tracking for the DPDP Act's inactivity rule.

It sits on top of [`@sahmati/node`](../node), which holds the rules and the data. It uses only the Web `Request` and `Response` that route handlers receive, so it works with Next 14, 15 and 16 and doesn't import `next` itself.

## Install

```bash
npm install @sahmati/next @sahmati/node kysely
npm install @sahmati/widgets          # the ready-made banner and privacy centre (optional)
```

Node.js 22 or later. Routes that use Sahmati need the Node.js runtime (`export const runtime = 'nodejs'`), not Edge: they talk to your database.

## Set up

One instance per server process. `sahmatiSingleton` keeps it across hot reloads in `next dev`, and runs `migrate()` once:

```ts
// lib/sahmati.ts
import 'server-only';
import { createSahmati } from '@sahmati/node';
import { sahmatiSingleton } from '@sahmati/next';
import { db } from './db';   // your Kysely instance (Postgres, MySQL or SQLite)

export const getSahmati = () => sahmatiSingleton(() => createSahmati({
  db,
  encryptionKey: process.env.SAHMATI_KEY,
  config: { /* contact, urls, purposes, processors... see @sahmati/node */ },
}));
```

Use a function, as above, rather than a value made at import time: `next build` imports your modules and shouldn't open the database.

Then say who is signed in. Next has no standard user object, so you map your session to a principal. Use the user's id only; never a field the user or your app can change, like a plan or role:

```ts
// lib/principal.ts
import { auth } from './auth';   // Auth.js, Clerk, iron-session, ...

export async function currentPrincipal() {
  const session = await auth();
  return session?.user?.id ? { type: 'user', id: session.user.id } : null;
}
```

## The privacy API

```ts
// app/api/privacy/[[...sahmati]]/route.ts
import { createRouteHandlers } from '@sahmati/next';
import { getSahmati } from '@/lib/sahmati';
import { currentPrincipal } from '@/lib/principal';

export const runtime = 'nodejs';
export const dynamic = 'force-dynamic';

export const { GET, POST } = createRouteHandlers(getSahmati, {
  principal: () => currentPrincipal(),
  bannerPurposes: ['analytics'],     // cookie/tracking banner (guests get a visitor cookie)
  consentPurposes: ['marketing'],    // default: every consent-based purpose
});
```

This serves the [Sahmati HTTP API](../../spec/http.md) at `/api/privacy`, the same one the Express router and the Laravel package serve, so [`@sahmati/widgets`](../widgets) works as-is:

```tsx
// app/privacy/page.tsx
'use client';
import { PrivacyCentre } from '@sahmati/widgets/react';

export default function Privacy() {
  return <PrivacyCentre api="/api/privacy" />;
}
```

`principal` receives the `Request`, so you can also read a bearer token or cookie from it. The options are the same as the Express router's (`requestTypes`, `instantAccess`, `visitorCookie`, `rateLimit`...). Answers are sent with `Cache-Control: no-store`. POST bodies must be JSON and at most 16 KB.

**Client IP.** Guests are rate-limited by IP, and the IP is saved with each consent record. Proxies append to `X-Forwarded-For`, and anything to the left of what your own proxy added was sent by the client, so Sahmati reads the address `trustedProxies` entries from the right (default 1: one proxy, as on Vercel or behind one load balancer). Use `trustedProxies: 2` behind a CDN plus a load balancer, `0` when nothing in front sets the header, or `clientIp: (req) => req.headers.get('cf-connecting-ip')` to read your platform's own header. Only a valid IP address is kept.

**Rate limits** are per minute and kept in memory, per process. With several servers, pass `rateLimit.limiter` (Redis, Upstash...) or `rateLimit: false` and limit elsewhere.

**Visitor cookie:** a random UUID, HttpOnly, SameSite=Lax. It is Secure when the request came over HTTPS; set `visitorCookie: { secure: true }` in production.

If the route isn't a catch-all, set `basePath` to where it is mounted (default `/api/privacy`).

## Consent checks

In a server component or server action:

```ts
import { hasConsent } from '@sahmati/next';

if (!(await hasConsent(getSahmati(), await currentPrincipal(), 'marketing'))) redirect('/privacy');
```

Around a route handler (403 JSON without consent; pass `onDenied` to answer differently):

```ts
import { withConsent } from '@sahmati/next';

export const POST = withConsent(getSahmati, 'marketing', async (req) => {
  // ...send the newsletter
  return Response.json({ ok: true });
}, { principal: () => currentPrincipal() });
```

Both follow `sahmati.consents.has()`: no for a guest, for a withdrawn or never-given consent, for a child where the purpose is blocked, and while an erasure request restricts processing.

Next.js middleware runs on the Edge runtime, where the database usually isn't reachable, so check consent in the page, action or route instead.

## Activity (Third Schedule inactivity)

If you turned on inactivity erasure, record visits so the period counts from the last one. In your root layout:

```ts
import { trackActivity } from '@sahmati/next';

await trackActivity(getSahmati(), await currentPrincipal());   // at most once an hour per person, never throws
```

## Everything else

Rights requests, holds, logs, retention jobs, breaches and processor notifications are all in [`@sahmati/node`](../node): call them on the instance from `getSahmati()`. Run the jobs (`sahmati.retention.run()`, `sahmati.checkDeadlines()`, `sahmati.processors.deliverPending()`) from a cron route or a scheduled task.

See the [Next.js demo](../../examples/next-demo).

## License

Apache-2.0
