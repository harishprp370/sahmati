# @sahmati/node

Building blocks for India's **Digital Personal Data Protection Act, 2023** and the **DPDP Rules, 2025**, embedded in your Node.js app. It covers consent, notices, rights requests, retention and breach records.

Sahmati (सहमति) means *consent*. This package implements the language-neutral [Sahmati spec](../../spec) and passes its conformance suite, the same suite the [Laravel package](../laravel) runs.

> Sahmati helps you keep the records and run the processes the law asks for. It is not legal advice, and installing it does not make an app compliant on its own.

## Install

```bash
npm install @sahmati/node kysely
```

You need Node 22 or newer and a [Kysely](https://kysely.dev) instance for your database (PostgreSQL, MySQL 8 or SQLite; tested on PostgreSQL 17, MySQL 8.4 and SQLite in CI). SQL Server is not supported. Sahmati keeps its tables under the `sahmati_` prefix and leaves your own tables alone.

## Set up

```ts
import { createSahmati } from '@sahmati/node';
import { db } from './db'; // your Kysely instance

export const sahmati = createSahmati({
  db,
  encryptionKey: process.env.SAHMATI_KEY, // encrypts access-request exports at rest
  config: {
    contact: 'Privacy Desk, privacy@yourapp.in, +91-80-0000-0000',
    urls: { withdraw: 'https://yourapp.in/privacy', rights: 'https://yourapp.in/privacy/requests' },
    purposes: {
      account: {
        name: 'Your account', basis: 'legitimate_use', legitimate_use: 'voluntary', data_items: ['name', 'email'],
        description: 'We use your name and email to run your account.',
      },
      marketing: {
        name: 'Offers and news', basis: 'consent', data_items: ['email'],
        description: 'We email you offers. You can stop any time.', retention_days: 30,
      },
    },
    processors: { mailer: { name: 'Mail provider', purposes: ['marketing'] } },
  },
});

await sahmati.migrate(); // creates or upgrades tables and syncs purposes; safe on every deploy
```

`migrate()` records the schema it has applied in `sahmati_schema_version` and runs only the numbered steps an install has not had yet, so a database created by any earlier version is upgraded in place. Several servers can run it at once (it takes a database lock on Postgres and MySQL).

The config is checked at start-up. For example, a response time over 90 days (Rule 14) or a log hold under a year (Rule 8(3)) stops the app with an `INVALID_CONFIG` error. All settings and their defaults are in [spec/config.md](../../spec/config.md).

## Consent

```ts
const notice = await sahmati.notices.publish(['marketing']); // versioned, never edited

await sahmati.consents.grant(user, 'marketing', { source: 'signup', ip: req.ip });
await sahmati.has(user, 'marketing');           // true
await sahmati.consents.withdraw(user, 'marketing'); // emits consent.withdrawn with processors: ['mailer']
await sahmati.consents.history(user);            // proof of consent, s.6(10)
```

A person is any object with an `id`. The `type` defaults to `'user'`; set it, as in `{ type: 'admin', id: 5 }`, when you have more than one kind of account. User 5 and Admin 5 are never mixed up.

Checks are **closed by default**. If the database can't be reached, `has()` returns `false`. Set `consent.on_failure` to `'cache'` or `'open'` to change this.

**Children (s.9).** Mark a child with `principals.markChild(user)`. Consent must then come from a verified guardian (`principals.addGuardian(child, parent, { kind: 'parent', method: 'digilocker', verified: true })`, then `grant(child, purpose, { actor: 'guardian', actor_ref: guardian.id })`). Purposes with `child_blocked: true` are never allowed for children.

### Express

```ts
import { requireConsent, trackActivity } from '@sahmati/node/express';

app.use(trackActivity(sahmati)); // keeps the inactivity clock current
app.post('/newsletter', requireConsent(sahmati, 'marketing'), handler); // 403 without consent
```

By default both use `{ type: 'user', id: req.user.id }` and read no other field of `req.user`, so a field such as `type: 'premium'` on your user object never changes who the person is. Apps with more than one kind of user pass `{ principal: (req) => ({ type: 'admin', id: req.user.id }) }`. In your own code, pass principal refs (`{ type, id }`), not your user objects.

### JSON API (for front ends and `@sahmati/widgets`)

```ts
import { sahmatiRouter } from '@sahmati/node/express';

app.use('/api/privacy', sahmatiRouter(sahmati, {
  bannerPurposes: ['analytics'],   // cookie/tracking banner (guests get a visitor cookie)
  consentPurposes: ['marketing'],  // default: every consent-based purpose
}));
```

This serves the [Sahmati HTTP API](../../spec/http.md), so [`@sahmati/widgets`](../widgets) works with it as-is. Answers are sent with `Cache-Control: no-store`. Requests are rate-limited per minute (`rateLimit`: `requests`, `consents`, `banner`, `reads`). The built-in limiter is in memory and per process, and keys guests by `req.ip`: behind a proxy set `app.set('trust proxy', ...)`, and with several servers pass `rateLimit.limiter` (for example a Redis-backed one) or `rateLimit: false` and limit elsewhere. The guest cookie holds a random UUID; set `visitorCookie: { secure: true }` in production (by default it is Secure when the request came over HTTPS, including `X-Forwarded-Proto: https`). POST bodies must be JSON, which blocks plain cross-site form posts. Don't enable credentialed CORS on this path.

For Next.js, use [`@sahmati/next`](../next). For another framework (Fastify, Hono, Koa...), the routes are also available without Express: `createApi(sahmati, options).handle(request)` takes a plain description of the request (method, path, parsed body, principal, IP, cookies) and returns the status, JSON body and any cookie to set, or `null` when no route matches.

## Rights requests

Your app verifies who is asking, then tells Sahmati how it did so:

```ts
const request = await sahmati.requests.open(user, 'erasure', 'otp'); // due in 30 days; restricts processing now
await sahmati.requests.complete(request.id, {}, { by: 'staff:42' });   // erases what isn't held, lists the holds
await sahmati.requests.reject(request.id, 'unverifiable'); // a reason is required
```

`start`, `complete` and `reject` take `{ by }`, saved as the request's `handled_by`. An erasure that has started erasing can't be rejected (`ERASURE_STARTED`): complete it.

Sahmati can only export or erase data it knows about, so register where your data lives:

```ts
sahmati.personalData.register('users', {
  principalType: 'user',
  export: (ref) => db.selectFrom('users').select(['name', 'email']).where('id', '=', ref.id).execute(),
  // skip() is true for items under a hold or already erased: leave those alone.
  erase: async (ref, skip) => {
    if (await skip(`users/${ref.id}`)) return [];
    await db.updateTable('users').set({ name: 'Deleted user', email: null }).where('id', '=', ref.id).execute();
    return [`users/${ref.id}`];
  },
});
```

Erasure runs each source in turn, outside any transaction, and saves each one's result on the request (`request.progress`). If one throws, `complete()` rethrows, the request stays `in_progress` and the person stays restricted. Call `complete()` again (from a retry job, say) and only the failed sources run. Each item is erased once and recorded in `sahmati_erasures`, so later retention runs never erase or report it twice. Use `sahmati.personalData.onBeforeErase()` to note what processors need to find the person; it runs once, before the first erasure.

Request types are `access`, `correction`, `completion`, `update`, `erasure`, `grievance` and `nomination`. Access and erasure are carried out by `complete()`. For the other types, make the change in your app first, then call `complete()`.

### Encryption keys

Access exports and other request responses are encrypted with AES-256-GCM when `encryptionKey` is set. Use 32 random bytes (`openssl rand -base64 32`, as a string, or a `Buffer`); the AES key is derived from it with HKDF-SHA256. Each stored value names the key that wrote it.

To change the key, keep the old one readable, then re-encrypt:

```ts
createSahmati({ db, config, encryptionKey: process.env.SAHMATI_KEY, previousEncryptionKeys: [process.env.SAHMATI_OLD_KEY!] });
const { reencrypted, unreadable } = await sahmati.requests.reencrypt(); // safe to repeat; also encrypts responses stored before a key was set
```

Once `reencrypt()` reports `unreadable: 0`, remove the old key. A response no configured key can open does not break anything: `find()` returns `{ contact, unreadable: true, export: 'unreadable' }`, lists show `export_state: 'unreadable'`, and erasure still overwrites it. Lists (`forPrincipal()`, `GET /`) never decrypt access exports: their `response` is null and `export_state` (`available`, `erased`, `unreadable`) says what `find()` will return.

## Logs and holds

```ts
await sahmati.log(user, 'update', { purpose: 'account', resource: `orders/${order.id}`, actor: 'staff:42' }); // keeps orders/123 for a year (Rule 8(3))
await sahmati.holds.add(user, 'legal', { law_ref: 'Income Tax Act s.44AA', until: '2033-03-31' }); // nothing is erased while held
await sahmati.logs.share(user, 'mailer', ['email'], 'marketing'); // shows up in access exports
```

## Jobs

Run these from your scheduler (cron, BullMQ, a serverless timer):

```ts
await sahmati.checkDeadlines(); // every few minutes: overdue requests, breach reminders, processor notifications due
await sahmati.retention.run();  // daily: erasure after holds end, retention.due, inactivity
```

Both are safe to run on several servers at once: no event is emitted twice. Events are in memory and best-effort (see [Events](#events)); processor notifications are not, see [Processors](#processors).

## Breaches

```ts
const breach = await sahmati.breaches.record({ kind: 'confidentiality', description: 'Backup bucket was public' });
// report_due_at = aware_at + 72h; breach.report_due_soon 24h before, breach.report_overdue after
await sahmati.breaches.notify(breach.id, user, 'email', { description, consequences, mitigation, safety_steps });
await sahmati.breaches.reportDraft(breach.id); // Rule 7(2)(b)(i)–(vi)
await sahmati.breaches.markReported(breach.id, { cause, remediation });
await sahmati.breaches.close(breach.id);       // only once reported
```

A breach goes `open` → `reported` → `closed`; any other move fails with `BREACH_STATE`.

## Processors

Processors with a `notify` setting are told when a person withdraws consent (s.6(6), `instruction: 'stop_processing'`) or is erased (s.8(7)(b), `instruction: 'erase'`). The notification is saved in `sahmati_processor_notifications` in the same transaction as the withdrawal or erasure, then sent after commit. If the process stops first, or the send fails, `checkDeadlines()` (or `sahmati.processors.deliverPending()`) sends it later, with backoff (6 tries over about 7.5 hours), and several servers can run it at once. Delivery is at least once: de-duplicate on `delivery_id`.

```ts
const sahmati = createSahmati({
  db,
  config: {
    processors: {
      mailer: { name: 'MailCo', purposes: ['marketing'], data_items: ['email'],
        notify: { webhook: 'https://mailco.example/hooks/privacy', secret: process.env.MAILCO_SECRET } },
      crm: { name: 'CRM', purposes: ['marketing'], notify: { handler: 'crm' } },
    },
  },
  notifiers: { crm: async (n) => crm.forget(n.payload?.identifiers) },  // throw to retry
  identify: async (ref, processor) => ({ email: (await users.find(ref.id))?.email }),  // captured before erasure
  encryptionKey: process.env.SAHMATI_KEY,  // notifications hold identifiers: encrypted at rest
});
```

Webhooks are the same as the Laravel package: a JSON body (`event`, `processor`, `delivery_id`, `principal`, `identifiers`, `data_items`, `at`, `instruction`, and `purpose` for withdrawals) with `X-Sahmati-Event`, `X-Sahmati-Delivery`, `X-Sahmati-Timestamp` and, with a secret, `X-Sahmati-Signature: sha256=HMAC_SHA256(secret, timestamp + "." + body)`. Check the signature and reject old timestamps. Identifiers are removed once delivered. After the last try the row is `failed` and `processor.notification_failed` is emitted; `sahmati.processors.retryFailed()` sends those again. `processors.forPrincipal(ref)` lists what was sent about a person. Processors without `notify` get no row: tell them from the events below.

## Events

```ts
sahmati.on('consent.withdrawn', async (e) => {
  for (const p of e.processors) await tellProcessor(p, e.principal);   // typed per event
});
sahmati.on('*', (e) => audit.write(e));
sahmati.events.onError((err, e) => logger.error({ err, event: e.event }));
```

Listeners run after the change is saved. A listener that throws never breaks the call that caused the event; it goes to `onError` and is not retried, and a process that stops after the write can lose an event. Use `notify` (above) for anything that must reach a processor. The full list of events is in [spec/events.md](../../spec/events.md).

## Errors

Every error is a `SahmatiError` with a `code`, such as `NO_PUBLISHED_NOTICE`, `CHILD_NEEDS_GUARDIAN` or `REQUEST_CLOSED`. All codes are listed in [spec/behaviour.md](../../spec/behaviour.md).

## Known limitations

See [CHANGELOG.md](CHANGELOG.md#known-limitations).

These settings are accepted and validated but not used yet: `consent.record_retention_years` (consent records are kept until you prune them), `children.age_threshold` (mark children with `principals.markChild()`), `retention.inactivity.class`, and the processor fields `contract_has_security_clause` and `active`.

## License

Apache-2.0
