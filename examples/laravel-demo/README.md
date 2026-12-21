# Sahmati Laravel demo

A small Laravel 13 app that uses [`sahmati/laravel`](../../packages/laravel) from this repo.

The app writes only its sign-up page; everything else comes from Sahmati's ready-made screens (`Route::sahmati()`).

| Page | Shows |
|---|---|
| `/` | Sign-up using `<x-sahmati::consent-form />`; the `<x-sahmati::banner />` cookie banner |
| `/privacy` | Sahmati privacy centre: turn uses on/off, history, requests, download |
| `/privacy/notice` | Current notice |
| `/newsletter` | Route guarded by `sahmati.consent:marketing` |
| `/privacy-admin` | Sahmati staff console: requests with holds, breaches and the Board report |
| `/api/privacy` | Sahmati JSON API |

Phone numbers are stored encrypted and shown masked.

## Run it

```bash
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed      # syncs purposes and publishes the first notice
php artisan serve
```

Then open http://localhost:8000.

Things to try:
- Sign up with the newsletter ticked, open `/newsletter`, withdraw on `/privacy`, then open `/newsletter` again (403).
- Ask for erasure and complete it on `/privacy-admin`. The account is kept under the one-year Rule 8(3) hold.
- Tick "I am under 18" and try to give consent.

## Tests

```bash
php artisan test
```

The tests cover sign-up and consent, the route guard, access export, erasure with a hold followed by the retention job, the child block, and breach recording.

> Demo only: there are no passwords, and every signed-in user can open `/privacy-admin`.
