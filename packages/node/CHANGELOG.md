# Changelog

## Unreleased

- Rule 8(3) log holds are one row per resource (`resource`, `resource_hash`, unique per person); `migrate()` adds the columns and splits older holds.
- The retention job pages every scan by id (500 rows), filters inactive people by cut-off date in SQL, and skips already-reported withdrawals in SQL.
- Fixed: the table-prefix plugin also prefixed query aliases (`consents as c`), which broke the purpose-retention query. It now prefixes only Sahmati's own tables.
- Fixed: `migrate()` failed on MySQL, which has no `CREATE INDEX IF NOT EXISTS`. Tests now run on MySQL 8.4 and Postgres 17 in CI.
- New index `consents (principal_type, principal_id, purpose_key, at)`.

## 0.1.0 (unreleased)

First release. Implements spec 0.1.0 and passes all 17 conformance cases.

- Consent ledger (append-only, linked to the notice shown), children and guardians, legitimate uses.
- Versioned notices with Rule 3 checks; re-notice campaigns that reach each person once.
- Rights requests: access (export encrypted at rest), correction, erasure with restriction and holds, grievance, nomination; 90-day cap; overdue events.
- Holds (legal, Rule 8(3) one-year log hold, purpose holds), processing and sharing logs.
- Retention job: erasure after holds end, purpose retention events, Third Schedule inactivity with a 48-hour warning.
- Breach register with 72-hour deadline, reminders, Rule 7 notice checks and a Board report draft.
- Express middleware: `requireConsent`, `trackActivity`.
- `sahmatiRouter()`: the JSON API from spec/http.md (overview, consents, history, requests, notice, banner with a visitor cookie), used by `@sahmati/widgets`.
- Works with any Kysely dialect (Postgres, MySQL, SQLite, SQL Server). Node 22+.

### Fixed before release (review, phases 1–2)

- `deny` over a grant is a withdrawal (C-10); `start()` can't reopen a closed request; one principal state per person.
- Each item is erased once (H-6), recorded in a new `erasures` table; retention runs no longer repeat erasures or events. Erasure runs source by source outside any transaction, saves progress on the request (new `progress` column), and retries only failed sources. The erase callback's second argument is now `skip` (held or already erased). One failing source no longer stops the retention job; the error goes to `events.onError`.

### Known limitations

- Same as the Laravel package: per-resource Rule 8(3) holds are coarse, no inactivity exemptions, age is not read from date of birth, consent records are not auto-pruned, no database-level immutability.
- The withdraw and complete/reject locks are per process. With several servers, a double submit can still race; the database guards stop a closed request from changing.
- Processor webhooks (the Laravel `notify` feature) and server-rendered screens are not in the Node package yet; use `@sahmati/widgets` for the UI. Listen to `consent.withdrawn` and `principal.erased` and call your processors yourself.
