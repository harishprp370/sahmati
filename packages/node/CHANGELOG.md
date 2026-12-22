# Changelog

## 0.2.1 - 2026-12-22

Implements spec 0.2.1 and passes all 38 conformance cases. Webhook processors now need `notify.secret` and an `https://` URL.

- **R-10 (new):** a second erasure request while one is open is refused with `ERASURE_ALREADY_OPEN`.
- **Retention job:** one failing step no longer stops the others; the error goes to `events.onError`.
- **Principals:** a missing or empty id is refused (it became the string `"undefined"`, shared by every such caller).
- **Webhooks need a secret and `https://`** (`http://localhost` allowed for testing). Unsigned webhooks are no longer sent.

Fixed, from a release-readiness review:

- **H-4:** `retention.due` decided "is this withdrawal still the latest record?" by record id, which comes from each server's clock, so a re-grant from a server whose clock was behind could be missed and the data of someone who consents again reported for erasure. It now uses ledger order (seq, C-3). A later `deny` (for example "Reject" on the banner) no longer cancels the withdrawal's `retention.due`; only a new grant does.
- **R-9:** parallel `requests.open()` calls for one person could pass `requests.max_open`. The count and the insert now run in one transaction behind a lock on the person's state row.
- **Retention job:** a `beforeErase` hook that throws for one person no longer stops inactivity erasure (and the rest of the job) for everyone after them; it is reported to `events.onError`.
- **migrate():** upgrading a database where two notices shared a scope and version no longer fails at step 7; the later ones get the next free versions (ids, and so consent links, don't change). On MySQL, `migrate()` now throws if it can't take its lock within 300 s instead of running the steps unlocked.
- **Encryption:** AES-GCM values are decrypted with a fixed 16-byte tag; values that are too short are refused. (Node 22 otherwise accepts truncated tags.)
- **Consent records:** `ip` is kept only if it is a valid IP address, and `source` is cut to 32 characters, so header values can't break the insert on Postgres or strict MySQL. New export `cleanIp()`.
- Records now match `spec/schemas` (checked on SQLite, Postgres and MySQL in CI).

- New `createApi()` (exported from the main entry): the spec/http.md routes without Express, for other frameworks. `sahmatiRouter()` and `@sahmati/next` are now thin adapters over it; their behaviour is unchanged. `readCookie()`, `serializeCookie()` and `MAX_BODY_BYTES` are exported too.

## 0.2.0 - 2026-12-22

First published release. Version 0.1.0 was never published; its notes are kept below, and this section lists what changed since. Implements spec 0.2.0 and passes all 37 conformance cases. `migrate()` upgrades any earlier database (schema version 9).

### Node review, section 2 and the rest of 1.9

Scale and config:

- The retention job's erasure of released items (H-3) only loads people with no active hold left or a hold that ended since its last complete run (kept in the `retention.released_until` marker), so people waiting on long holds are no longer passed to every erase handler every day.
- Fixed: when an erase source failed during an inactivity erasure, the person could still be marked anonymised and was then never retried. They now stay for the retention job.
- The `consent.on_failure: 'cache'` fallback is bounded (10,000 entries, expired ones dropped first).
- Config validation now matches Laravel's `sahmati:validate`: purpose keys must be lowercase letters, digits or `_`; every purpose needs a `description` (Rule 3(b)(ii)); `erasure.mode` must be `anonymise` or `delete`; `children.age_threshold` must be 1 to 18. **Breaking**: a config with a purpose that has no description now fails at start-up. Spec cases `config-004` to `config-007`.
- `isDuplicate()` (used for every "insert once" guard) recognises unique-key violations by driver error code (Postgres 23505, MySQL 1062, SQLite UNIQUE/PRIMARY KEY) instead of any message mentioning "constraint", so a NOT NULL or length error is no longer swallowed as "already exists" (review 2.2).

Data and schema (review 2.3 – 2.7):

- An erasure (request or inactivity) now also removes personal data from Sahmati's own records (spec H-7): consent records lose `ip` and `user_agent` (the decision, notice and time stay as proof), closed requests lose `details`, and nominees are revoked with name and contact cleared. New `principals.scrub()`. Request details and nominees are still stored in plain text until then; encrypt the database if that matters to you.
- Access exports expire (spec H-8): new `requests.export_days` (default 30). The retention job replaces older exports with `export: 'expired'` (new `export_state` value `expired`), reading only exports that became due since its last run. New `requests.expireExports()`; `retention.run()` returns `exports_expired`.
- Pruning (spec H-9), off by default: `retention.prune_after_days` (at least `log_hold_days`) makes the retention job delete processing and sharing logs, closed non-erasure requests, delivered or failed processor notifications and ended holds older than that. New `retention.prune()`; `run()` returns `pruned`.
- New `holds.release(id, at?)`: ends a hold (sets `until`) so the retention job erases what it kept. Spec conformance op `hold.release`, case `retention-006`.
- Notice versions are unique per locale and set of purposes (`notices.scope_hash`, unique with `version`); a publish that loses a race takes the next version. Schema step 7 (`SCHEMA_VERSION` 7) adds and backfills the column. If an existing database already has two notices with the same version for the same purposes, the unique index cannot be created: renumber one first.
- Spec cases `config-008` (`prune_after_days` below `log_hold_days`) and `config-009` (`export_days` below 1).

Consent and identity (review 2.8 – 2.14):

- **Breaking** (2.8): `requireConsent`, `trackActivity` and `sahmatiRouter` no longer pass `req.user` itself as the principal, which made a `type` field on the user object (`'customer'`, `'premium'`) the principal type, so a change of that field made the person someone else. The default is now `defaultPrincipal(req)` = `{ type: 'user', id: String(req.user.id) }` (exported from `@sahmati/node/express`); pass `principal` to map users yourself.
- `POST /consents/:purpose` accepts `notice_id` and `POST /banner` accepts `notice_ids` (`{ purpose: id }`): a grant cites the notice the person was shown rather than whatever is current when the request arrives (2.9). An id that is not a published notice covering the purpose answers `422 NO_PUBLISHED_NOTICE`.
- Consent records have a `seq` (1, 2, 3 … per person and purpose, unique) and the latest record is the highest `seq`, not the latest `at`: with clock skew between servers a withdrawal could sort before the grant it withdrew (2.10). The unique key also guards withdrawals across servers: of two at once, one is saved and the other finds nothing to withdraw (2.14; the per-process lock stays as a fast path). Schema step 8 (`SCHEMA_VERSION` 8) adds the column; older records keep `seq` null and sort first.
- `consents.has()` reports the error it falls back on (`onError`), instead of returning `false` silently (2.11).
- `child_exemption` must name the Fourth Schedule entry (contain "Fourth Schedule"); config validation fails otherwise, and a blank value is no exemption (2.12). Spec case `config-010`.
- Known limitation, documented in spec/http.md (2.13): banner choices made as a visitor are not copied to the account at sign-in.

HTTP router (review 2.15 – 2.20):

- **Breaking** (2.17): the guest cookie holds a random UUID (`randomUUID()`) instead of a ULID, whose first part is its creation time; old ULID cookies are ignored and the visitor gets a new id. The cookie is `Secure` when the request came over HTTPS (`req.secure` or `X-Forwarded-Proto: https`) unless `visitorCookie.secure` says otherwise.
- **Breaking** (2.15/2.16): `rateLimit` takes per-bucket limits (`requests` 10, `consents` 30, `banner` 30, `reads` 120 a minute), a `key(req)` and a `limiter` you can back with a shared store; consent changes and banner reads are now limited too. The memory limiter drops expired windows instead of clearing every window at once.
- The banner saves all choices in one transaction (new `consents.recordChoices()`); one bad purpose saves none (2.18).
- The overview lists the 50 newest requests and the history the 500 newest records (2.19): `requests.forPrincipal(p, { limit, before })`, `consents.history(p, purpose?, db?, limit?)`. `GET /requests/:id` uses the new `requests.findFor(p, id)`.
- New `requests.max_open` (default 10): `open()` fails with `TOO_MANY_OPEN_REQUESTS` (HTTP 422) past it (2.20). Spec case `request-009`.

Breaches, requests, API shape (review 2.21 – 2.26):

- **Breaking** (2.21, spec B-5): breaches move `open` → `reported` → `closed`. `close()` needs a reported breach (closing an open one used to stop the overdue reminder); `markReported()`, `markInitialNotice()` and `extend()` refuse a closed breach and `extend()` an already reported one, with the new `BREACH_STATE` error; an unknown id fails with `NOT_FOUND` before anything is written. Conformance ops `breach.report`, `breach.close`, case `breach-002`.
- `requests.start(id, { by })`, `complete(id, response, { by })` and `reject(id, reason, note, { by })` save your staff reference as the new `handled_by` column (2.22). Schema step 9 (`SCHEMA_VERSION` 9).
- **Breaking** (2.23, spec R-6): rejecting an erasure that has started erasing fails with `ERASURE_STARTED`, instead of lifting the restriction after some data was already gone. Complete it instead.
- Typed events (2.24): `on('consent.withdrawn', (e) => e.processors)` knows each event's fields (`EventPayloads`, `EventOf`); no cast needed.
- Options objects (2.25): `log(p, action, { purpose, resource, fields, actor, db })`, `holds.add(p, kind, { law_ref, until, scope, db })`, `principals.addGuardian(p, guardian, { kind, method, verified, verification_ref })`. The positional forms still work.
- **Breaking** (2.26): dates in records and events are always ISO 8601 UTC to the second (`2027-06-01T10:00:00Z`), as in the Laravel package. They used to keep milliseconds unless they were zero, so a fixed test clock and production gave different formats. The database keeps milliseconds.

### Node review, 1.3 (processor duties survive a crash)

- New: processor notifications, the same feature as the Laravel package. A processor with `notify: { webhook, secret?, headers?, timeout? }` or `notify: { handler }` (a function passed as `createSahmati({ notifiers })`) gets one `sahmati_processor_notifications` row per withdrawal (`instruction: 'stop_processing'`, s.6(6)) and erasure (`instruction: 'erase'`, s.8(7)(b)). The row is written in the same transaction as the withdrawal, the erasure request's completion, or the inactivity-erasure claim, and sent after commit.
- New `sahmati.processors`: `deliverPending()` sends rows never sent (the process stopped after commit) or due for a retry, claiming each with a conditional update and a 5-minute lease, so several servers can run it; `checkDeadlines()` calls it and returns `processors: { delivered, retrying, failed }`. Six tries with backoff (1 min, 5 min, 15 min, 1 h, 6 h), `attempts` and `last_error` recorded, then `failed` and the new `processor.notification_failed` event; `retryFailed()`, `find()`, `forPrincipal()`, `idle()`, `Processors.signature()`.
- New `identify` option: what each processor needs to find the person, captured before erasure (kept sealed on the erasure request across retries), stored encrypted when an `encryptionKey` is set, and removed once delivered. Processor `data_items` is now sent in the payload.
- Webhook format and signature match the Laravel package (spec PN-2): one model in the spec, new rule PN-4 for the delivery guarantee.
- Decision: only processor notifications go through the outbox, not every event. They are the duties the Act puts on the fiduciary toward processors, and they have an external receiver to retry against. The other events are informational for the app, or are re-derived from saved state by the jobs (`request.overdue`, breach reminders, `retention.due`); writing each one to a table would grow it for no guarantee anyone needs. Events stay best-effort in-process notifications, documented as such.
- `migrate()` step 6 creates the table (`SCHEMA_VERSION` 6).

### Node review, 1.4 (encryption keys) and schema versions

- Encrypted values are written as `enc:v2:<key id>:...` with a key derived by HKDF-SHA256 (was `sha256(secret)`). `enc:v1:` values from earlier versions are still read. `encryptionKey` may be a string or raw bytes.
- New `previousEncryptionKeys`: old keys still accepted for reading. New `requests.reencrypt()` rewrites stored responses with the current key (and encrypts ones stored before a key was set), in batches, and reports what it could not read.
- Fixed: after a key change, or with the key removed, `requests.forPrincipal()` and `GET /` returned 500, and erasure failed in `wipeExports()` on every retry. An undecryptable response now reads as `{ contact, unreadable: true, export: 'unreadable' }`, and erasure overwrites old exports without decrypting them. The erased-export marker holds no personal data and is stored unencrypted.
- Changed: `requests.forPrincipal()` no longer decrypts access exports. Their `response` is null; the new `export_state` field (`available`, `erased`, `unreadable`, or null) says what `requests.find()` returns. `GET /requests/:id` reads the full request.
- `migrate()` now keeps a `sahmati_schema_version` record and runs numbered, idempotent steps, replacing "create what is missing" plus ad hoc upgrades. Any earlier install (0.1.0 tables, or ones upgraded by the steps below) starts at 0 and is brought up to date; later releases add steps. It holds a database lock while it runs on Postgres and MySQL. `SCHEMA_VERSION` is exported. Tested from a 0.1.0-shaped database on SQLite, MySQL and Postgres.
- Fixed: a 0.1.0 database never got `data_requests.progress`, so the first erasure after upgrading failed.
- Fixed: two processes running `migrate()` at once could both insert the same purpose and fail on its unique key.

### Node review, 1.10 and packaging

- Supported databases are PostgreSQL, MySQL and SQLite; SQL Server is no longer claimed (its DDL and `limit` are not valid T-SQL).
- MySQL: `data_requests.response` and `progress` (access exports, erasure progress) are `longtext`, as MySQL `text` stops at 64 KB. `migrate()` widens them on existing MySQL installs. A test stores a 200 KB export and a 64-character identity method on every database in CI.
- Config validation: `retention.rules_commencement` must be a real `YYYY-MM-DD` date, `table_prefix` only letters, digits and `_`, `retention.inactivity.period_days` at least 1, and a purpose's `retention_days` 0 or more. Spec conformance cases `config-001` to `config-003`.
- Settings that are accepted but not used yet are marked so in the types and README: `consent.record_retention_years`, `children.age_threshold`, `retention.inactivity.class`, and processor `data_items`, `contract_has_security_clause`, `active`.
- README: "each event fires once" now says what holds: no event is emitted twice, but events are in memory and a crash after the write can lose one.
- Packaging: `prepack` builds `dist/`, so `npm publish` from a clean checkout ships code. CommonJS users get CommonJS types (`.d.cts`, split `exports` conditions), checked with publint and are-the-types-wrong on the packed tarball in CI (`npm run lint:package`). CI uses `npm ci` and adds a job on the lowest peers, Kysely 0.27 and Express 4.18. Tag `node-v*` publishes to npm with provenance.
- Removed unused code: `unitOfWork`, `EventBuffer`, `_Generated`.

- Rule 8(3) log holds are one row per resource (`resource`, `resource_hash`, unique per person); `migrate()` adds the columns and splits older holds.
- The retention job pages every scan by id (500 rows), filters inactive people by cut-off date in SQL, and skips already-reported withdrawals in SQL.
- Fixed: the table-prefix plugin also prefixed query aliases (`consents as c`), which broke the purpose-retention query. It now prefixes only Sahmati's own tables.
- Fixed: `migrate()` failed on MySQL, which has no `CREATE INDEX IF NOT EXISTS`. Tests now run on MySQL 8.4 and Postgres 17 in CI.
- New index `consents (principal_type, principal_id, purpose_key, at)`.

### Node review, phase 1

- Fixed: a `CamelCasePlugin` (or any plugin that renames columns) on your Kysely silently turned off the child, restriction and notice checks. Sahmati now builds its own Kysely from your connection without your plugins (`db.withoutPlugins()`), plus its table prefix.
- Fixed: an erasure request completed, and `principal.erased` fired, when no registered source could erase anything for that principal type (none registered, export-only sources, or a `principalType` that didn't match). `complete()` now throws `NO_ERASURE_SOURCE` and the request stays open; the inactivity job skips such people and reports the error. New `personalData.canErase(ref)`.
- Fixed: a second erasure request erased nothing when the data had come back after the first (the person signed in again). Erase-once (H-6) is now per erasure: `principal_states.erasure_generation` goes up each time an erasure starts and `erasures.generation` records which one erased a resource. Retries and later retention runs stay in the same erasure. `personalData.erase()` and `eraseSource()` take the generation.
- Fixed: after an inactivity erasure with held items, one `touch()` stopped the held items from ever being erased and left the person restricted. Inactivity erasure now sets an explicit `principal_states.inactivity_erased_at`, which activity does not clear.
- Fixed: two servers running the inactivity job at once both emitted `principal.erased`. The job claims the person with one conditional update first.
- Fixed: the first two state writes for a new person at once (`touch()` and `markChild()`) failed on the unique key and lost one of them; the loser now retries as an update. `requests.open()` saves an erasure request and its restriction in one transaction and emits events after commit.
- `migrate()` adds the new columns and replaces the `erasures_once` unique index with `erasures_generation` on existing databases.
- Spec: 7 new conformance cases (retention jobs H-3, H-4, H-5; `NO_ERASURE_SOURCE`; erasing returned data), new ops `data.add` and `principal.touch`.

## 0.1.0 (not published)

First release. Implements spec 0.1.0 and passes all 17 conformance cases.

- Consent ledger (append-only, linked to the notice shown), children and guardians, legitimate uses.
- Versioned notices with Rule 3 checks; re-notice campaigns that reach each person once.
- Rights requests: access (export encrypted at rest), correction, erasure with restriction and holds, grievance, nomination; 90-day cap; overdue events.
- Holds (legal, Rule 8(3) one-year log hold, purpose holds), processing and sharing logs.
- Retention job: erasure after holds end, purpose retention events, Third Schedule inactivity with a 48-hour warning.
- Breach register with 72-hour deadline, reminders, Rule 7 notice checks and a Board report draft.
- Express middleware: `requireConsent`, `trackActivity`.
- `sahmatiRouter()`: the JSON API from spec/http.md (overview, consents, history, requests, notice, banner with a visitor cookie), used by `@sahmati/widgets`.
- Works with PostgreSQL, MySQL and SQLite through Kysely. Node 22+.

### Fixed before release (review, phases 1–2)

- `deny` over a grant is a withdrawal (C-10); `start()` can't reopen a closed request; one principal state per person.
- Each item is erased once (H-6), recorded in a new `erasures` table; retention runs no longer repeat erasures or events. Erasure runs source by source outside any transaction, saves progress on the request (new `progress` column), and retries only failed sources. The erase callback's second argument is now `skip` (held or already erased). One failing source no longer stops the retention job; the error goes to `events.onError`.

### Known limitations

- Same as the Laravel package: per-resource Rule 8(3) holds are coarse, no inactivity exemptions, age is not read from date of birth, consent records are not auto-pruned, no database-level immutability.
- The withdraw and complete/reject locks are per process. With several servers, a double submit can still race; the database guards stop a closed request from changing.
- Server-rendered screens are not in the Node package; use `@sahmati/widgets` for the UI.
- In-process events are best-effort (not retried, lost if the process stops after the write). Processor duties go through `notify`, which is durable.
