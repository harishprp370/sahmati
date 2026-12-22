# Changelog

All notable changes to `sahmati/laravel`. This project follows [Semantic Versioning](https://semver.org); before 1.0, minor versions may include breaking changes.

## [0.2.1] - 2026-12-22

Implements spec 0.2.1 and passes all 38 conformance cases. **Upgrading:** run `php artisan vendor:publish --tag=sahmati-migrations` and `php artisan migrate` (a new `update_sahmati_tables_0_4` migration), then `php artisan sahmati:validate`. Webhook processors now need `notify.secret` and an `https://` URL.

Fixed, from an independent re-check of the package:

- **Inactivity erasure without a warning:** when the `InactivityNotice` listener threw (mail down), the person was still marked as warned and erased 48 hours later. Now the mark is undone, the error reported, and the warning tried again on the next run. One failing step of `sahmati:retention` no longer stops the others.
- **R-10 (new):** a second erasure request while one is open is refused with `ERASURE_ALREADY_OPEN`. Two open erasures ran the erase handlers and `PrincipalErased` twice.
- **Storage sources:** an empty id, `.` or `..` in a path like `uploads/{id}/` listed (and erased) every person's files. Such ids are now refused, and `PrincipalRef` refuses an empty id or type.
- **Rate limits:** each route group now has its own named limiter keyed by user (or IP), with defaults in code, so 30 banner reads no longer block withdrawing consent, and configs published before 0.2 keep their limits. `ui.throttle` takes numbers per minute; `throttle:N,1` strings still work.
- **Processor webhooks:** a send job claims its row, so duplicate jobs send once; a late failure no longer marks a delivered row as failed; `sahmati:processors --stuck` also finds rows whose retry job was lost, and queues each once; identifiers are read again for each change.
- **Webhooks need a secret and `https://`** (`http://localhost` allowed for testing). Unsigned webhooks are no longer sent.
- **Erasure:** holds are read once per source instead of once per resource. `RunErasure` has a 30-minute timeout, under its one-hour overlap lock.
- **Breach report draft** counts notifications in the database instead of loading every row.
- **Exports** are checked against `requests.export_days` when downloaded, even if the retention job has not run.
- **Requests:** at most `requests.max_per_day` (default 20) per person in 24 hours, because instant access requests close at once and so never count toward `max_open`.
- **Banner:** the same answer again is not stored again. `Sahmati::ui()->recordChoices()` no longer returns 404 for purposes the screens don't show (sign-up forms). Nested `purposes` arrays return 422, not 500.
- **Staff console:** an invalid breach step shows a message instead of a 500; breach report fields are limited to 10,000 characters.
- **Sources:** a second unnamed `model()` source on the same table throws instead of silently replacing the first.
- **`sahmati:install --force`** no longer overwrites `config/sahmati.php`.
- **`sahmati:validate`** accepts whole numbers given as strings (what `env()` returns), and says when the database is behind the package.
- **Databases:** the notice lookup works on SQLite with a table prefix (it used `whereJsonContains`); the retention query has a SQL Server branch; the notice delivery index takes the table prefix (renamed by the new migration).
- **Upgrades:** the update migrations can run again after stopping half way; `0_3` renumbers duplicate notice versions before adding its unique index; people erased for inactivity by 0.1.0 get their marker, so their erasure finishes when holds end.
- **Requirements:** Laravel 11.22 or later on 11.x (what CI tests). CI adds PHP 8.5, MariaDB, MySQL and PostgreSQL on Laravel 11–13, a table-prefix run and a weekly run. The split workflow publishes a tag only after its tests pass, and no longer force-pushes.

Fixed, from a release-readiness review:

- **H-4:** `RetentionDue` decided "is this withdrawal still the latest record?" by time and id, which come from each server's clock; it now uses ledger order (seq, C-3). A later `deny` (for example "Reject" on the banner) no longer cancels it; only a new grant does.
- **H-6:** two runs of one erasure (a queued retry and a press of Complete) could both start a new erasure generation and overwrite each other's progress. `RunErasure` now has `WithoutOverlapping` per request, and the generation is claimed under a lock on the request row, in the same transaction as the progress that records it, so a crash between the two can't start it twice either.
- **RunErasure:** when every retry fails, `failed()` records `failed_at` and `failed_error` on the request's progress (shown on the staff console) and reports the exception. The request stays in progress and the person restricted until someone presses Complete again.
- **R-9:** parallel opens for one person could pass `requests.max_open`; the count now runs in the insert's transaction behind a lock on the person's state row.
- Records now match `spec/schemas` (checked in the test suite).

## [0.2.0] - 2026-12-22

Implements spec 0.2.0 and passes all 37 conformance cases. Upgrading from 0.1.0: publish and run the new migrations (see "Upgrading from 0.1.0" below). Apps on MySQL could not install 0.1.0 at all; 0.2.0 fixes that.

### Parity with the Node review, section 2 and 1.9

Scale and config:
- The retention job's erasure of released items (H-3) only loads people with no active hold left or a hold that ended since its last complete run (the `retention.released_until` marker), instead of every restricted person every day.
- Fixed: when an erase source failed during an inactivity erasure, the person could still be marked anonymised and was then never retried.
- `sahmati:validate` also checks processor `notify` settings like the Node package: exactly one of `webhook` or `class`, an http(s) webhook URL, a positive `timeout`. Spec cases `config-004` to `config-007` cover the checks both packages now share (purpose key format, `description`, `erasure.mode`, `children.age_threshold`).
- "Insert once" guards (Rule 8(3) holds, markers, notice deliveries, erasure records) no longer use `insertOrIgnore()`, which on MySQL and SQLite also ignores NOT NULL and length errors. New `Support\InsertOnce` inserts in a savepoint and treats only `UniqueConstraintViolationException` as "already there".

Data and schema:
- An erasure (request or inactivity) now also removes personal data from Sahmati's own records (spec H-7): consent records lose `ip` and `user_agent`, closed requests lose `details`, and nominees are revoked with name and contact cleared. New `PrincipalManager::scrub()`.
- Access exports expire (spec H-8): new `requests.export_days` (default 30); the retention job replaces older exports with `export: 'expired'`. New `RequestManager::expireExports()`; `RetentionManager::run()` returns `exports_expired`.
- Pruning (spec H-9), off by default: `retention.prune_after_days`. New `RetentionManager::prune()`; `run()` returns `pruned`.
- New `HoldManager::release($hold, $at = null)`: ends a hold so the retention job erases what it kept (conformance case `retention-006`).
- Notice versions are unique per locale and set of purposes (`notices.scope_hash`, unique with `version`; hidden from `toArray()`). A publish that loses a race takes the next version.
- New migration `update_sahmati_tables_0_3` (additive): run `php artisan sahmati:install` and `php artisan migrate`.

Consent and identity:
- `POST /api/privacy/consents/{purpose}` accepts `notice_id` and `POST /api/privacy/banner` accepts `notice_ids`: a grant cites the notice the person was shown. `PrivacyCentre::setConsent()` and `recordChoices()` take it as a new last argument.
- Consent records have a `seq` (unique per person and purpose); the latest record is the highest `seq`, not the latest `at`, so server clock skew can't put a withdrawal before its grant. Two concurrent withdrawals no longer both save and both notify processors: the second finds the purpose already withdrawn.
- `has()` reports the exception it falls back on (`report()`) instead of hiding it.
- `child_exemption` must name the Fourth Schedule entry, and a blank value is no exemption (it used to count as one: `'' !== null`). Spec case `config-010`.
- Principals are still the model's morph class and key, which no user field can change (the Node package now does the equivalent).

HTTP:
- **Breaking**: the guest cookie holds a random UUID v4 instead of a ULID (whose first part is its creation time); old cookies are ignored. It is `Secure` when `session.secure` is on or the request is HTTPS.
- Routes are throttled per bucket from the new `sahmati.ui.throttle` config (`requests` 10, `consents` 30, `banner` 30, `reads` 120 a minute); consent changes and banner reads were not throttled before.
- The banner checks every choice before saving and saves them in one transaction.
- The privacy centre lists the 50 newest requests and the 500 newest consent records (`PrivacyCentre::requestsFor($p, $limit)`, `ConsentLedger::history(..., $limit)`).
- New `requests.max_open` (default 10): `RequestManager::open()` throws `TOO_MANY_OPEN_REQUESTS`, shown as a 422 (spec case `request-009`).

Breaches and requests:
- **Breaking** (spec B-5): breaches move `open` → `reported` → `closed`. `close()` needs a reported breach; `markReported()`, `markInitialNotice()` and `extend()` refuse a closed one and `extend()` a reported one, with `BREACH_STATE`. `BreachManager` methods also take an id; an unknown id throws the new `NOT_FOUND` code. New `BreachManager::find()`. Conformance case `breach-002`.
- `RequestManager::start()`, `complete()` and `reject()` take `by:`, saved in the new `data_requests.handled_by` column (in `update_sahmati_tables_0_3`; if you already ran that migration from an unreleased build, roll it back and run it again). The staff console passes the signed-in user.
- **Breaking** (spec R-6): rejecting an erasure that has started erasing throws `ERASURE_STARTED` instead of lifting the restriction.

### Processor notifications are saved with the change (PN-4)
- The `ProcessorNotification` rows are now written in the same database transaction as the withdrawal, the erasure request's completion, or the inactivity-erasure claim (they were written by the `ConsentWithdrawn` / `PrincipalErased` listeners after the change, so a crash in between lost them). A rolled-back withdrawal leaves no row. Send jobs are still dispatched after commit.
- New `php artisan sahmati:processors --stuck` (`ProcessorNotifier::sendStuck()`): queues rows saved more than 15 minutes ago that were never attempted (the process stopped between commit and queueing). Schedule it.
- Removed `ProcessorNotifier::handleWithdrawn()` / `handleErased()` and their listener registrations; `queue()` is called directly. If you registered them as listeners yourself, remove those registrations.
- Spec rule PN-4 states this delivery guarantee for both packages; the Node package gained the same feature.

### Upgrading from 0.1.0
Run `php artisan sahmati:install` (or `vendor:publish --tag=sahmati-migrations`) and `php artisan migrate`. The new migration `update_sahmati_tables_0_2` only adds columns and indexes, and splits existing Rule 8(3) holds into one row per resource.

### Fixed
- After an `APP_KEY` change without the old key in `APP_PREVIOUS_KEYS`, the privacy centre's request list, the admin screens and erasure (wiping earlier exports) threw `DecryptException`. A request `response` or `progress` that cannot be decrypted now reads as `['unreadable' => true]` (plus `'export' => 'unreadable'` on access requests), and erasure overwrites old exports without reading them. Key rotation is documented in the README.
- The tables migration failed on MySQL: two default index names (`erasures`, `processor_notifications`) were over MySQL's 64-character limit. Principal and erasure indexes now have explicit short names. On SQLite or Postgres, an existing 0.1.0 install keeps its old index names and works as before.
- Tests now run on MySQL 8.4 and Postgres 17 in CI, as well as SQLite.

### Added
- `sahmati:validate` also checks that `retention.rules_commencement` is a real `YYYY-MM-DD` date, `table_prefix` has only letters, digits and `_`, `retention.inactivity.period_days` is at least 1 and a purpose's `retention_days` is 0 or more (spec cases `config-001` to `config-003`, shared with the Node package).

### Changed (review, phase 3: scale)
- Rule 8(3) log holds are one row per resource (`holds.resource`, `holds.resource_hash`, unique per person), so each resource is kept only as long as its own logs need, and concurrent logs no longer lose updates.
- The retention job filters inactive people by cut-off date in SQL and streams every scan in chunks (`lazyById`), instead of loading whole tables. Withdrawals already reported or granted again are skipped in SQL, so they aren't rescanned every day.
- `processors()->retryFailed()` and model export/erasure (`personalData()->model()`) stream rows instead of loading them all.
- `notices()->current()` finds the notice in SQL and is memoised per request.
- `consents()->has()` reads the person's state once per request and memoises answers per request; the memo is cleared for a person on any consent, state or hold write.
- New indexes: `consents (principal_type, principal_id, purpose_key, at)` and `data_requests (status, due_at)`.
- A scale test (`pest --group=slow`, run in CI) checks the retention run and `has()` stay bounded with 100,000 people.

### Fixed (parity with the Node review)
- An erasure request completed, and `PrincipalErased` fired, when no registered source could erase for that principal type (none registered, an HTTP source with only an export URL, or sources for another type). `complete()` now throws `SahmatiException` with code `NO_ERASURE_SOURCE` and the request stays open; the inactivity job skips such people and reports the error. New `personalData()->canErase($ref)`; `handler()` takes an optional `for:` principal type.
- A second erasure request erased nothing when the data had come back after the first (an anonymised row filled in again). Erase-once (H-6) is now per erasure: `principal_states.erasure_generation` goes up each time an erasure starts and `erasures.generation` records which one erased a resource; retries and later retention runs stay in the same erasure. `personalData()->erase()` and `eraseSource()` take the generation.
- After an inactivity erasure with held items, `touch()` stopped the held items from ever being erased. Inactivity erasure now sets an explicit `principal_states.inactivity_erased_at`, which activity does not clear. Restricted people no longer get an inactivity notice.
- Two servers running the retention job at once could both send the inactivity notice or both erase and dispatch `PrincipalErased`. Both steps now claim the person with a conditional update first.
- `requests()->open()` saves an erasure request and its restriction in one transaction and dispatches events after commit.
- `update_sahmati_tables_0_2` adds the columns above and replaces the erasures unique key with one that includes the generation.
- Conformance: the runner supports the new spec ops `data.add` and `principal.touch` and passes the 7 new cases (24 in all).

### Development (review, phase 4: tooling)
- Static analysis with Larastan at level 6 (`composer analyse`) and code style with Pint, laravel preset (`composer format`, `composer format:test`). CI runs both, plus `composer validate --strict`, and a `--prefer-lowest` test run on PHP 8.2 / Laravel 11.
- Models have `@property` docblocks for every column, so IDEs and static analysis in your app see their types. Controllers, relations and collection-returning methods have return types.

## [0.1.0] - 2026-12-21

First public release. Implements spec v0.1 (`spec/` in the repository) and passes all 17 conformance cases.

### Fixed before release (review, phase 1)
- Saying no after saying yes (unticking a box, Reject on the banner, `deny`) is now recorded as a withdrawal and tells processors (spec rule C-10).
- `requests()->start()` can no longer reopen a completed or rejected request.
- `principal_states` has a unique key on the person, so one person can't get two conflicting states.
- A personal-data model whose owner type can't be worked out now throws on first use instead of being skipped silently during access and erasure. `for:` accepts a class name or a morph alias in every case.
- `composer.json` now requires `laravel/framework`, which the code needs. README fixes: `consent.on_failure` (not `fail_open`), 30-day default, `withoutOverlapping()->onOneServer()` in the schedule example. Unused settings are marked as such in the config.

### Fixed before release (review, phase 2)
- Each item is erased once (spec H-6). A new `sahmati_erasures` table records what was erased; the daily retention job no longer re-runs erase handlers, re-sends `PrincipalErased` or re-notifies processors every day for people with a long hold. When a hold ends, the event lists only the newly erased items.
- Erasure runs as a queued, retryable `RunErasure` job, source by source and outside any transaction, so an HTTP or file failure can't leave the database and the outside world out of step. Each source's result is saved on the request (new `progress` column, shown in the admin screen); a failed request stays `in_progress` and only the failed sources run again. Identifiers for processors are captured once, before anything is erased, and kept (encrypted) for retries.
- One failing source no longer stops the retention job for everyone else.
- Access exports are built before the request row is locked.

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
