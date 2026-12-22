# Sahmati Next.js demo

A small Next.js 16 (App Router) shop using [`@sahmati/next`](../../packages/next), [`@sahmati/node`](../../packages/node) and [`@sahmati/widgets`](../../packages/widgets) from this repo. It is the Next.js twin of the [Laravel demo](../laravel-demo).

| Page | Shows |
|---|---|
| `/` | Sign-up with an unticked newsletter box next to its notice; the cookie banner (`<ConsentBanner />`) for the "analytics" purpose |
| `/privacy` | The privacy centre widget: turn uses on and off, history, rights requests, download your data |
| `/newsletter` | A server component that only shows with "marketing" consent (`hasConsent`) |
| `/api/privacy/*` | The Sahmati JSON API (`createRouteHandlers`) |

The data is in SQLite (`data/demo.sqlite`) through Node's built-in `node:sqlite`, so there is nothing native to compile. Sign-in is a plain cookie with a user id, so you can switch people in one click; never do that in a real app.

## Run it

Build the packages once, then start the app:

```bash
cd packages/node && npm install && npm run build && cd ../..
cd packages/widgets && npm install && npm run build && cd ../..
cd packages/next && npm install && npm run build && cd ../..
cd examples/next-demo && npm install && npm run dev
```

Then open http://localhost:3100. Node.js 22.13 or later.

Things to try:
- As a guest, answer the banner. Reload: it stays answered (visitor cookie).
- Sign up with the newsletter ticked, open `/newsletter`, turn the newsletter off on `/privacy`, then open `/newsletter` again.
- On `/privacy`, ask for a copy of your data and download it.

Erasure requests stay open here: this demo has no staff screen (the Laravel demo does). Complete them from code with `sahmati.requests.complete(id)`.

To start again, stop the server and delete `data/demo.sqlite*`.
