# Changelog

## Unreleased

First version, for `@sahmati/node` 0.2.

- `createRouteHandlers(sahmati, options)`: the Sahmati JSON API (spec/http.md) as App Router `GET` and `POST` handlers for `app/api/privacy/[[...sahmati]]/route.ts`, on Web `Request`/`Response` only. Same options and answers as the Express router: visitor cookie, rate limits, JSON-only POSTs (16 KB), `Cache-Control: no-store`. The instance can be a value, a promise or a function.
- `withConsent()` for route handlers, `hasConsent()` for server components and server actions.
- `trackActivity()` for the Third Schedule inactivity rule, throttled per person.
- `sahmatiSingleton()`: one instance per process across `next dev` hot reloads, migrated once.
