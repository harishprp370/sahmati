# Behaviour rules

Each rule has an ID. Conformance cases reference these IDs.

## Purposes & notices
- **P-1** A purpose with `basis = consent` MUST have no `legitimate_use`; with `basis = legitimate_use` it MUST have one.
- **P-2** `data_items` MUST have at least one entry.
- **N-1** Publishing a notice MUST fail if any of `data_items`, `description` (from purposes), `withdraw_url`, `rights_url`, `complaint_info`, `contact` is empty (Rule 3, s.6(3)).
- **N-2** A published notice MUST NOT change. Edits create a new version.
- **N-3** The "current notice" for a purpose is the latest published notice that covers it in the requested locale, falling back to `en`.

## Consent
- **C-1** `grant`, `deny` and `withdraw` each append a record; nothing is updated.
- **C-2** `grant` MUST reference a published notice that covers the purpose. If none is given, the current notice is used; if there is none, `grant` MUST fail.
- **C-3** Consent state for (principal, purpose) = the action of the latest record. `granted` only if that action is `grant`. Records are ordered by `seq`, a counter per (principal, purpose) that each new record sets to the latest record's `seq` + 1 under a unique key, not by the server clock: with clock skew between servers, a withdrawal must still follow the grant it withdraws. Two writes at once cannot both follow the same record: the one that loses reads the latest record again (so a second concurrent withdrawal finds nothing to withdraw, C-5). Records from before `seq` existed have none and sort before every record that has one, then by `at`.
- **C-4** `has(purpose)` returns:
  - `true` for `legitimate_use` purposes (unless the principal is restricted, see R-2);
  - for `consent` purposes, `true` only if the state is `granted`.
- **C-5** `withdraw` on a purpose that is not granted is a no-op returning the current state (no record).
- **C-6** Granting a purpose with `basis = legitimate_use` MUST fail (nothing to consent to).
- **C-7** If the principal `is_child`, `grant` MUST have `actor = guardian` with a verified guardian (`verified_at` set) unless the purpose has `child_exemption`. `child_exemption` names the Fourth Schedule entry (Rule 12) and must contain the words "Fourth Schedule"; config validation fails otherwise, and a blank value is no exemption.
- **C-8** If the principal `is_child` and the purpose is `child_blocked` without `child_exemption`, `has()` MUST return `false` and `grant` MUST fail (s.9(3)).
- **C-9** Withdrawal MUST emit `consent.withdrawn`, listing the processors whose `purposes` include the purpose (s.6(6)).
- **C-10** `deny` while the state is `granted` is a withdrawal: it MUST record `withdraw` (not `deny`) and emit `consent.withdrawn` as in C-9. Otherwise people who untick a box or press Reject after accepting would withdraw without processors being told (s.6(4), s.6(6)).

## Guard
- **G-1** The guard (middleware) allows the request only if `has(purpose)` is true for the current principal.
- **G-2** With no authenticated principal, the guard denies (`401`/`403`, port's idiom).
- **G-3** If the consent store cannot be read, behaviour follows `consent.on_failure` (`closed` default → deny; `cache`; `open`). The error is always reported (Laravel `report()`, Node `onError`), never silently swallowed.

## Rights requests
- **R-1** `due_at` = `created_at` + `requests.response_days` (config). `response_days` MUST be between 1 and 90 (Rule 14(3)); config validation fails otherwise.
- **R-2** Opening an `erasure` request sets `restricted_at` on the principal, in the same transaction as the request; `request.opened` and `principal.restricted` are emitted after commit. While restricted, `has()` returns `false` for every purpose that is not covered by an active hold. A hold covers a purpose when its scope contains `purpose:<key>`. Rejecting the erasure request lifts the restriction unless another erasure request is open; data is only erased after an erasure request is completed (or by the inactivity rule, H-5). Completing or rejecting a closed request fails with `REQUEST_CLOSED`.
- **R-3** Completing an `erasure` request:
  - items covered by active holds are kept; the response lists the holds (kind, law_ref, until);
  - everything else is anonymised via the app's registered erase handlers (D-025); hard delete only if the model opts in;
  - emits `request.completed` and `principal.erased` (with processors to notify, s.8(7)(b));
  - fails with `NO_ERASURE_SOURCE`, and the request stays open, when no registered data source can erase data of the principal's type (no source with an erase handler for that type). The inactivity rule (H-5) skips such a principal and reports the error;
  - external erasures (files, HTTP) MUST NOT run inside a database transaction. Each source's outcome is recorded on the request, the request is `completed` only when every source has succeeded, and a failed source can be retried without repeating the others. Until then the request stays open (`in_progress`) and the principal stays restricted.
- **R-4** An `access` request export MUST contain: personal data from registered export handlers, the processing summary (purposes + consent history), and the sharing log (s.11(1)).
- **R-5** Every response (completed or rejected) MUST include the contact from config (Rule 9).
- **R-6** A request may be rejected only with a `rejected_reason`. An erasure request that has started erasing (it has `progress`) MUST NOT be rejected (`ERASURE_STARTED`): some data may already be gone, so it can only be completed. Ports SHOULD let the caller record who handled a request (`handled_by`).
- **R-7** When `now > due_at` and status is not `completed`/`rejected`, the deadlines job emits `request.overdue` once.
- **R-8** `nomination` requests create a Nominee on completion.
- **R-9** Opening a request fails with `TOO_MANY_OPEN_REQUESTS` when the principal already has `requests.max_open` (default 10) requests that are not `completed` or `rejected`.
- **R-10** Opening an `erasure` request fails with `ERASURE_ALREADY_OPEN` while the principal has another `erasure` request that is not `completed` or `rejected`: one erasure at a time, so data is erased and processors are told once.

## Retention & holds
- **H-1** Every processing log entry creates or extends a `rule_8_3` hold for that principal until `at + 365 days`.
- **H-2** A hold with `until` in the past is inactive. Releasing a hold sets its `until` to now (the row is kept as a record); releasing an inactive hold changes nothing.
- **H-3** The retention job erases items of a restricted principal once no active hold covers them, and marks the principal anonymised when no hold is left. It waits while an erasure request is still open.
- **H-6** Each resource is erased at most once per erasure. An erasure starts when an erasure request is first carried out, or when the inactivity rule (H-5) erases the principal; each start adds one to the principal's `erasure_generation`. Retries of the request and later runs of the retention job (H-3) belong to the same erasure. Erased resources are recorded with the generation (Erasure), and erase handlers skip them as if held. Later runs that erase nothing new emit nothing. When a later run erases newly released items, `principal.erased` lists only those items, with an empty `processors` list: processors were told when the erasure started. A later erasure request starts a new erasure, so data that came back after an earlier one (the person signed in again, a record was edited) is erased again.
- **H-4** Purpose retention: when consent for a purpose is withdrawn (and not granted again: only a later `grant`, in ledger order (C-3), cancels it; a later `deny` does not), `retention.due` fires once after `retention_days` (0 if null). The app erases data used only for that purpose, unless held.
- **H-7** When an erasure is carried out (an erasure request completes, or the inactivity rule H-5 erases the principal), Sahmati also removes personal data from its own records about the principal: consent records keep their action, purpose, notice and time (s.6(10)) but `ip` and `user_agent` are cleared; closed requests lose their `details`; nominees are revoked and their `name` and `contact` cleared; earlier access exports are wiped (R-3).
- **H-8** An access export is kept `requests.export_days` (default 30) after the request completed. The retention job then replaces it with `export: "expired"`.
- **H-9** Pruning (off unless `retention.prune_after_days` is set, at least `log_hold_days`): the retention job deletes processing and sharing logs, closed requests other than erasures, delivered or failed processor notifications, and holds whose `until` is older than that many days. Consent records, notices, markers and erasure records are not pruned.
- **H-5** Inactivity (only if `retention.inactivity.enabled`): when `now >= last_activity_at + period - 48h` and no notice sent, emit `principal.inactivity_notice`; when `now >= last_activity_at + period` and still inactive, treat as erasure for non-exempt purposes, but never earlier than `notice_hours` after the notice was actually sent (a late notice delays erasure). Any activity resets both (Rule 8). Before erasing, the job claims the principal with one conditional update (still unrestricted, notice and last activity unchanged) that sets `restricted_at` and `inactivity_erased_at`, so only one server erases and emits `principal.erased`. Activity after the erasure does not stop held items being erased later (H-3). Period start is the latest of `last_activity_at` and the Rules' commencement date (13 May 2027 for Rule 8).

## Breach
- **B-1** `report_due_at` = `aware_at` + 72h, or `extension_until` if set.
- **B-2** Recording a breach emits `breach.recorded`. The deadlines job emits `breach.report_due_soon` once from 24h before `report_due_at` (48h after awareness by default) and `breach.report_overdue` after `report_due_at` if `reported_at` is empty.
- **B-3** A breach notification's content MUST include description, consequences, mitigation, safety steps and contact (Rule 7(1)(a)–(e)); sending fails otherwise.
- **B-4** The report draft MUST include items Rule 7(2)(b)(i)–(vi), including a count of notifications sent.
- **B-5** A breach moves `open` → `reported` → `closed`. Only a reported breach can be closed (an open one stays open, so the overdue reminder still fires); a closed breach cannot be reported, extended or have its initial notice recorded; only an open one can be extended. Any other change fails with `BREACH_STATE`; an unknown id fails with `NOT_FOUND`.

## Logs
- **L-1** `share` actions MUST also write a sharing log entry.
- **L-2** Export (`R-4`) writes an `export` processing log entry.

## Re-notice
- **RN-1** A campaign sends the given notice to each principal in the audience once, records the delivery, and emits `notice.delivered` per principal.

## Processor notifications (PN)
- **PN-1** On `consent.withdrawn` and `principal.erased`, an implementation MAY notify each listed processor that has a `notify` setting (a signed webhook, or a channel of the port: a class in Laravel, a named function in Node), recording one ProcessorNotification per processor (status `pending` → `delivered` | `failed`). Processors without a `notify` setting get no row; the app tells them from the event.
- **PN-2** Webhook bodies are JSON with `event`, `processor`, `delivery_id`, `principal`, `identifiers`, `data_items`, `at`, and `purpose` plus `instruction: "stop_processing"` (withdrawal) or `instruction: "erase"`. Headers: `X-Sahmati-Event`, `X-Sahmati-Delivery`, `X-Sahmati-Timestamp`, and when a secret is set `X-Sahmati-Signature: sha256=HMAC_SHA256(secret, timestamp + "." + body)`.
- **PN-3** Identifiers are captured before erasure, stored encrypted, and removed once delivered. Delivery is retried with backoff (6 tries: then after 1 min, 5 min, 15 min, 1 h, 6 h), recording `attempts` and `last_error`; after the last try the status is `failed` and `processor.notification_failed` is emitted. A failed notification can be sent again (`retryFailed`).
- **PN-4** Delivery guarantee: the ProcessorNotification rows SHOULD be written in the same database transaction as the change that causes them (the withdrawal record; the erasure request's completion; the inactivity-erasure claim), so a crash after commit cannot lose them. Rows are sent after commit and, if that send never happens or fails, by a retry job that may run on several servers at once: each send claims its row with a conditional update (a lease that expires if the process dies). Delivery is at least once; processors de-duplicate on `delivery_id`. In-process events (`consent.withdrawn`, `principal.erased`, …) stay best-effort: listeners run once after commit and are not retried. Node: rows are saved in the transaction and sent by `processors.deliverPending()` (also run by `checkDeadlines()`). Laravel: rows are saved in the transaction, sent by queued jobs dispatched after commit, and rows whose job was never queued are sent by `sahmati:processors --stuck`.

## Data sources (DS)
- **DS-1** Besides the app's own models, personal data sources may be files on a storage disk (resource `disk:<disk>/<path>`) or HTTP APIs (resource `http:<name>/<id>`). Holds apply to these resources the same way.
- **DS-2** An HTTP erase that fails MUST fail the erasure, so the request is not marked complete.
