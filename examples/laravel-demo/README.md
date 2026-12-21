# Sahmati Laravel demo

A small Laravel 13 app that uses [`sahmati/laravel`](../../packages/laravel) from this repo.

| Page | Shows |
|---|---|
| `/` | Sign-up with the versioned notice; optional uses unticked; under-18 option |
| `/privacy` | Consents with one-click withdraw, consent history, access/erasure/grievance requests, JSON download |
| `/newsletter` | Route guarded by `sahmati.consent:marketing` |
| `/admin` | Complete or reject requests (holds shown); record a breach with its 72h deadline |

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
- Ask for erasure and complete it on `/admin`. The account is kept under the one-year Rule 8(3) hold.
- Tick "I am under 18" and try to give consent.

## Tests

```bash
php artisan test
```

The tests cover sign-up and consent, the route guard, access export, erasure with a hold followed by the retention job, the child block, and breach recording.

> Demo only: there are no passwords, and `/admin` has no access control.
