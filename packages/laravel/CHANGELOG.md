# Changelog

All notable changes to `sahmati/laravel`. This project follows [Semantic Versioning](https://semver.org); before 1.0, minor versions may include breaking changes.

## [0.1.0] - unreleased

First public release. Implements spec v0.1 (`spec/` in the repository) and passes all 16 conformance cases.

### Fixed before release (review, phase 1)
- Saying no after saying yes (unticking a box, Reject on the banner, `deny`) is now recorded as a withdrawal and tells processors (spec rule C-10).
- `requests()->start()` can no longer reopen a completed or rejected request.
- `principal_states` has a unique key on the person, so one person can't get two conflicting states.
- A personal-data model whose owner type can't be worked out now throws on first use instead of being skipped silently during access and erasure. `for:` accepts a class name or a morph alias in every case.
- `composer.json` now requires `laravel/framework`, which the code needs. README fixes: `consent.on_failure` (not `fail_open`), 30-day default, `withoutOverlapping()->onOneServer()` in the schedule example. Unused settings are marked as such in the config.

### Added
- **Purposes and notices**: purposes in config, synced to the database; versioned, immutable notices checked against Rule 3.
- **Consent**: append-only ledger linked to the notice shown; grant, deny, withdraw; `HasConsents` trait; `sahmati.consent` route middleware; fails closed.
- **Children**: child flag, verified guardians, purposes blocked for children (s.9).
- **Personal data**: `HasPersonalData` trait (encrypt, mask, export, anonymise, delete); registry of where each person's data lives.
- **Rights requests**: access, correction, completion, update, erasure, grievance, nomination; due dates; reject with reason; contact in every response.
- **Logs and holds**: processing and sharing logs; automatic one-year Rule 8(3) hold; legal holds; holds can keep purposes running during a restriction.
- **Retention job** (`sahmati:retention`): erasure when holds end, `retention.due` after withdrawal, optional Third Schedule inactivity rule with a 48-hour warning.
- **Breach register**: 72-hour deadline with extensions, reminders, per-person notices checked against Rule 7(1), Board report draft (Rule 7(2)(b)).
- **Re-notice campaigns** for consent taken before the Act (s.5(2)).
- **Ready-made screens** (`Route::sahmati()`): privacy centre, public notice, staff console; `<x-sahmati::consent-form />` and `<x-sahmati::banner />`; JSON API (`Route::sahmatiApi()`) following spec/http.md, with banner endpoints for guests and `no-store` caching headers.
- **Connectors**: files on any Laravel disk (S3, GCS, Azure Blob, R2, MinIO); HTTP data sources; processor notifications by signed webhook or custom class, queued, retried and logged.
- Commands: `sahmati:install`, `sahmati:validate`, `sahmati:sync`, `sahmati:deadlines`, `sahmati:retention`, `sahmati:processors`.

### Supported
PHP 8.2–8.4, Laravel 11, 12 and 13 (Guzzle 7 or 8).

### Known limitations
See "Known limitations" in the README: no multi-tenancy yet, one Rule 8(3) hold per person, no per-purpose exemptions for inactivity erasure, children must be marked by the app, consent record retention not enforced.
