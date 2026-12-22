# Changelog

## 0.2.1 - 2026-12-22

First version, for `@sahmati/node` 0.2.1.

- The client IP (rate-limit key and the `ip` saved with consent records) is read from the right of `X-Forwarded-For`, `trustedProxies` entries in (default 1), so a client can't choose it by sending the header itself. `clientIp` reads it your own way. Only a valid IP is kept.

- `createRouteHandlers(sahmati, options)`: the Sahmati JSON API (spec/http.md) as App Router `GET` and `POST` handlers for `app/api/privacy/[[...sahmati]]/route.ts`, on Web `Request`/`Response` only. Same options and answers as the Express router: visitor cookie, rate limits, JSON-only POSTs (16 KB), `Cache-Control: no-store`. The instance can be a value, a promise or a function.
- `withConsent()` for route handlers, `hasConsent()` for server components and server actions.
- `trackActivity()` for the Third Schedule inactivity rule, throttled per person.
- `sahmatiSingleton()`: one instance per process across `next dev` hot reloads, migrated once.
