# Next.js

`@sahmati/next` adds Next.js App Router helpers on top of [`@sahmati/node`](/guide/node). It uses only the Web `Request` and `Response`, so it doesn't depend on a particular Next version.

## Install

```bash
npm install @sahmati/next @sahmati/node kysely
npm install @sahmati/widgets   # banner and privacy centre (optional)
```

## One instance per process

```ts
// lib/sahmati.ts
import 'server-only';
import { createSahmati } from '@sahmati/node';
import { sahmatiSingleton } from '@sahmati/next';
import { db } from './db';

export const getSahmati = () => sahmatiSingleton(() => createSahmati({ db, config: { /* ... */ } }));
```

Pass a function, so `next build` doesn't open the database. `sahmatiSingleton` keeps the instance across hot reloads and runs `migrate()` once.

Then map your session to a person, using the id only:

```ts
// lib/principal.ts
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
  bannerPurposes: ['analytics'],
  trustedProxies: 1,   // proxies in front that append to X-Forwarded-For (Vercel: 1)
});
```

## The screens

```tsx
// app/components/privacy.tsx
'use client';
export { ConsentBanner, PrivacyCentre } from '@sahmati/widgets/react';
```

```tsx
// app/layout.tsx
<ConsentBanner api="/api/privacy" />

// app/privacy/page.tsx
<PrivacyCentre api="/api/privacy" />
```

## Consent checks

```ts
import { hasConsent, withConsent } from '@sahmati/next';

// server component or server action
if (!(await hasConsent(getSahmati(), await currentPrincipal(), 'marketing'))) redirect('/privacy');

// route handler: 403 without consent
export const POST = withConsent(getSahmati, 'marketing', handler, { principal: () => currentPrincipal() });
```

Middleware runs on the Edge runtime, where your database usually isn't reachable, so check consent in the page, action or route.

## Activity

```ts
// app/layout.tsx
await trackActivity(getSahmati(), await currentPrincipal());   // throttled, never throws
```

## Next steps

- Run the jobs (`retention.run()`, `checkDeadlines()`) from a cron route or scheduled task.
- The [package README](https://github.com/harishprp370/sahmati/tree/main/packages/next) and the [Next.js demo](https://github.com/harishprp370/sahmati/tree/main/examples/next-demo).
