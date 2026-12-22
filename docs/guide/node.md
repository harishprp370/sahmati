# Node.js and Express

`@sahmati/node` runs on Node.js 22 or later with a [Kysely](https://kysely.dev) instance for PostgreSQL, MySQL 8 or SQLite. It keeps its tables under the `sahmati_` prefix.

## Install

```bash
npm install @sahmati/node kysely
```

## Set up

```ts
import { createSahmati } from '@sahmati/node';
import { db } from './db'; // your Kysely instance

export const sahmati = createSahmati({
  db,
  encryptionKey: process.env.SAHMATI_KEY, // 32 random bytes: openssl rand -base64 32
  config: {
    contact: 'Privacy Desk, privacy@yourapp.in, +91-80-0000-0000',
    urls: { withdraw: 'https://yourapp.in/privacy', rights: 'https://yourapp.in/privacy' },
    purposes: {
      account: {
        name: 'Your account', basis: 'legitimate_use', legitimate_use: 'voluntary',
        data_items: ['name', 'email'], description: 'We use your name and email to run your account.',
      },
      marketing: {
        name: 'Offers and news', basis: 'consent', data_items: ['email'],
        description: 'We email you offers. You can stop any time.', retention_days: 30,
      },
    },
  },
});

await sahmati.migrate();                           // safe on every deploy
await sahmati.notices.publish(['account', 'marketing']);   // once, and whenever the text changes
```

The config is checked at start-up: for example, a response period over 90 days stops the app with `INVALID_CONFIG`.

## Record and check consent

```ts
await sahmati.consents.grant(user, 'marketing', { source: 'signup', ip: req.ip });
await sahmati.has(user, 'marketing');               // true; false if the database can't be read
await sahmati.consents.withdraw(user, 'marketing');
```

A person is any object with an `id` (and optionally a `type`).

## Express

```ts
import { requireConsent, trackActivity, sahmatiRouter } from '@sahmati/node/express';

app.use(trackActivity(sahmati));
app.post('/newsletter', requireConsent(sahmati, 'marketing'), handler);   // 403 without consent

app.use('/api/privacy', sahmatiRouter(sahmati, {
  bannerPurposes: ['analytics'],
  consentPurposes: ['marketing'],
}));
```

The router serves the [HTTP API](/reference/http-api) that the [widgets](/features/ui) use. For Fastify, Hono or Koa, the same routes are available without Express through `createApi()`.

## Register your personal data

```ts
sahmati.personalData.register('users', {
  export: (ref) => db.selectFrom('users').select(['name', 'email']).where('id', '=', ref.id).execute(),
  erase: async (ref, skip) => {
    if (await skip(`users/${ref.id}`)) return [];      // held or already erased
    await db.updateTable('users').set({ name: 'Deleted user', email: null }).where('id', '=', ref.id).execute();
    return [`users/${ref.id}`];
  },
});
```

## Run the jobs

```ts
await sahmati.checkDeadlines(); // every few minutes
await sahmati.retention.run();  // daily
```

Both are safe on several servers at once.

## Next steps

- [Next.js](/guide/next) if you use the App Router.
- [Rights requests](/features/rights-requests) and [breaches](/features/breaches).
- The full [package README](https://github.com/harishprp370/sahmati/tree/main/packages/node).
