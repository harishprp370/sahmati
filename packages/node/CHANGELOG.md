# Changelog

## 0.1.0 (unreleased)

First release. Implements spec 0.1.0 and passes all 16 conformance cases.

- Consent ledger (append-only, linked to the notice shown), children and guardians, legitimate uses.
- Versioned notices with Rule 3 checks; re-notice campaigns that reach each person once.
- Rights requests: access (export encrypted at rest), correction, erasure with restriction and holds, grievance, nomination; 90-day cap; overdue events.
- Holds (legal, Rule 8(3) one-year log hold, purpose holds), processing and sharing logs.
- Retention job: erasure after holds end, purpose retention events, Third Schedule inactivity with a 48-hour warning.
- Breach register with 72-hour deadline, reminders, Rule 7 notice checks and a Board report draft.
- Express middleware: `requireConsent`, `trackActivity`.
- `sahmatiRouter()`: the JSON API from spec/http.md (overview, consents, history, requests, notice, banner with a visitor cookie), used by `@sahmati/widgets`.
- Works with any Kysely dialect (Postgres, MySQL, SQLite, SQL Server). Node 22+.

### Known limitations

- Same as the Laravel package: per-resource Rule 8(3) holds are coarse, no inactivity exemptions, age is not read from date of birth, consent records are not auto-pruned, no database-level immutability.
- The withdraw and complete/reject locks are per process. With several servers, a double submit can still race; the database guards stop a closed request from changing.
- Processor webhooks (the Laravel `notify` feature) and server-rendered screens are not in the Node package yet; use `@sahmati/widgets` for the UI. Listen to `consent.withdrawn` and `principal.erased` and call your processors yourself.
