# Data model

All tables are prefixed `sahmati_` and live in the app's own database. Field names below are canonical; ports MAY map them to idiomatic names but MUST keep the meaning.

Common fields on every entity: `id` (ULID string), `created_at`, `updated_at` (UTC timestamps). Timestamps are shown as ISO 8601 UTC to the second (`2027-06-01T10:00:00Z`), in records, exports and events. When multi-tenancy is enabled, every table also has `tenant_id` and every query MUST be scoped by it.

## Principal reference
The app's own user (or other person) is referenced, never copied:
- `principal_type`: string (e.g. `App\Models\User`, `user`)
- `principal_id`: string

## Purpose
Declared in config, synced to the table on install/deploy (`sahmati:sync` / `sahmati.sync()`).

| Field | Type | Notes |
|---|---|---|
| `key` | string, unique | e.g. `marketing` |
| `name` | string | Display name |
| `basis` | enum `consent` \| `legitimate_use` | s.4 |
| `legitimate_use` | enum, required if basis = legitimate_use | `voluntary` (s.7(a)), `state_benefit` (b), `state_function` (c), `legal_obligation` (d), `court_order` (e), `medical_emergency` (f), `public_health` (g), `disaster` (h), `employment` (i) |
| `data_items` | string[] (min 1) | Itemised personal data used (Rule 3(b)(i), s.6(1)) |
| `description` | string | Goods/services/uses enabled (Rule 3(b)(ii)) |
| `retention_days` | int ≥ 0 \| null | After the purpose ends; null = until withdrawn/erased |
| `child_blocked` | bool | Tracking, behavioural monitoring or targeted ads (s.9(3)) |
| `child_exemption` | string \| null | Fourth Schedule reference when allowed for children |
| `active` | bool | |

## Notice
| Field | Type | Notes |
|---|---|---|
| `purpose_keys` | string[] | Purposes this notice covers |
| `version` | int | Increments per publish; never reused |
| `locale` | string | `en` in v1 |
| `body` | string (Markdown) | |
| `data_items` | string[] | Copied from purposes at publish |
| `withdraw_url` | string | Rule 3(c)(i) |
| `rights_url` | string | Rule 3(c)(ii) |
| `complaint_info` | string | How to complain to the Board, Rule 3(c)(iii) |
| `contact` | string | DPO / contact person, s.6(3), Rule 9 |
| `published_at` | timestamp \| null | Published notices are immutable |
| `scope_hash` | string | Internal: SHA-256 hex of `locale + "\n" + sorted purpose keys joined by ","`. Unique with `version`, so two publishes at once cannot take the same version |

## Consent record (append-only)
| Field | Type | Notes |
|---|---|---|
| `principal_type`, `principal_id` | | |
| `purpose_key` | string | |
| `notice_id` | string | Exact notice shown (s.6(10) proof) |
| `action` | enum `grant` \| `deny` \| `withdraw` | |
| `actor` | enum `self` \| `guardian` \| `nominee` | s.2(j), s.14 |
| `actor_ref` | string \| null | Guardian/nominee id |
| `source` | string ≤ 32, nullable | where the choice was made, e.g. `web`, `app`, `api`, `banner`, `signup`, `offline`, `import`. Longer values are cut to 32 |
| `ip`, `user_agent` | string \| null | |
| `at` | timestamp | |
| `seq` | int \| null | 1, 2, 3 … per (principal, purpose), unique; orders the records (C-3). Null on records from before it existed |

Rows MUST NOT be updated or deleted except by consent-record retention (default 7 years after the last action for that principal + purpose), and except that an erasure clears `ip` and `user_agent` (H-7).

## Guardian
| Field | Type | Notes |
|---|---|---|
| principal ref | | The child / person with disability |
| `guardian_type`, `guardian_id` | | The guardian (may be a user of the app) |
| `kind` | enum `parent` \| `disability_guardian` | |
| `verification_method` | enum `existing_record` \| `self_declared` \| `virtual_token` \| `digilocker` \| `court_order` \| `designated_authority` \| `local_committee` | Rules 10–11 |
| `verification_ref` | string \| null | Token id, order no. |
| `verified_at` | timestamp \| null | |

## Nominee (s.14)
principal ref, `name`, `contact`, `added_at`, `revoked_at`. An erasure revokes nominees and clears `name` and `contact` (H-7).

## Principal state
| Field | Notes |
|---|---|
| principal ref | |
| `is_child` | bool; age threshold from config (default 18) |
| `restricted_at` | Set on erasure request; processing for non-held purposes stops |
| `anonymised_at` | |
| `last_activity_at` | Last time the person approached the fiduciary (s.8(8), (11)); used by inactivity rule |
| `notified_inactivity_at` | When the 48h notice was sent (Rule 8(2)); cleared by activity |
| `inactivity_erased_at` | When the inactivity rule (H-5) erased the person. Never cleared by activity: the retention job (H-3) uses it to erase held items later |
| `erasure_generation` | integer, starts at 0; one more for each erasure started (H-6) |

## Data request
| Field | Type | Notes |
|---|---|---|
| principal ref | | |
| `type` | enum `access` \| `correction` \| `completion` \| `update` \| `erasure` \| `grievance` \| `nomination` | ss.11–14 |
| `status` | enum `open` \| `verified` \| `in_progress` \| `completed` \| `rejected` | |
| `actor` | enum `self` \| `guardian` \| `nominee` | |
| `identity_method` | string | How the app verified the person (D-022) |
| `details` | object \| null | Free form (e.g. fields to correct) |
| `due_at` | timestamp | `created_at` + grievance period |
| `rejected_reason` | enum `unverifiable` \| `frivolous` \| `legal_retention` \| `not_a_principal` \| `other` + text | s.12(3), s.15 |
| `response` | object \| null | MUST include the contact info (Rule 9). For an `access` request, `export` is the data bundle, or `"erased"` (wiped by an erasure), `"expired"` (after `requests.export_days`, H-8) or `"unreadable"` (encrypted with a key no longer configured) |
| `completed_at` | timestamp \| null | |
| `handled_by` | string \| null | Staff reference of whoever last started, completed or rejected it |
| `progress` | object \| null | Erasure only: identifiers captured for processors, the erasure generation, and each source's result (R-3) |
| `overdue_notified_at` | timestamp \| null | When `request.overdue` was emitted (R-7), so it is emitted once |
| `export_state` | `available` \| `erased` \| `expired` \| `unreadable` \| null | In lists only, where `response` is left out for access requests: what `find()` would return |

## Hold (blocks erasure)
| Field | Notes |
|---|---|
| principal ref | |
| `kind` | enum `legal` \| `rule_8_3` \| `purpose` |
| `law_ref` | e.g. "PMLA s.12, 5 years" |
| `scope` | string[]: data items or resources held |
| `until` | timestamp \| null (null = until released; releasing a hold sets `until` to now) |
| `resource` | string \| null: the one resource a `rule_8_3` hold keeps; null for other holds |
| `resource_hash` | SHA-256 hex of `resource`; unique per principal ref |

`rule_8_3` holds are created automatically: processing logs and the personal data they relate to are kept for 1 year from the date of processing. There is one hold per logged resource (`scope` is `[resource]`); a later log of the same resource only moves its `until` later, so each resource is kept for a year from its own last processing.

## Processing log
principal ref, `actor` (user/system id), `action` (`read` \| `create` \| `update` \| `delete` \| `export` \| `share`), `purpose_key`, `resource`, `fields` (string[]), `at`.

## Sharing log (s.11(1)(b))
principal ref, `recipient_id` (processor or other fiduciary), `recipient_kind` (`processor` \| `fiduciary`), `data_items`, `purpose_key`, `at`.

## Processor
`key`, `name`, `purposes` (string[]), `data_items`, `contract_has_security_clause` (bool, Rule 6(1)(f)), `active`.

## Breach
| Field | Notes |
|---|---|
| `aware_at` | When the fiduciary became aware |
| `occurred_at` | \| null |
| `kind` | enum `confidentiality` \| `integrity` \| `availability` (s.2(u)) |
| `description`, `location`, `likely_impact` | Rule 7(2)(a) |
| `data_items` | |
| `affected_count` | |
| `initial_notice_at` | Board notified "without delay" |
| `report_due_at` | `aware_at` + 72h, or `extension_until` |
| `extension_until` | \| null |
| `reported_at` | Detailed report sent |
| `cause`, `mitigation`, `remediation`, `findings` | Rule 7(2)(b) |
| `status` | enum `open` \| `reported` \| `closed` (B-5: in that order only) |

## Breach notification (per affected person)
`breach_id`, principal ref, `channel` (`account` \| `email` \| `sms` \| `whatsapp` \| `other`), `sent_at`, `content` (must cover Rule 7(1)(a)–(e)).

## Re-notice campaign (s.5(2))
`notice_id`, `audience` (description), `created_at`; deliveries: principal ref, `channel`, `sent_at`, `acknowledged_at`.

## Erasure
Principal ref, `resource`, `source` (the erase handler's name), `request_id` (nullable), `generation` (the principal's `erasure_generation` when erased), `erased_at`. Unique per (principal, generation, resource). Lets each erasure erase a resource once (H-6).

## Marker
`key` (unique), `at`. Records one-time job actions so they are not repeated (e.g. `retention.due` per withdrawal).

## ProcessorNotification
`processor`, `event`, principal ref, `payload` (encrypted; JSON body of PN-2 without `delivery_id`, which is the row id), `channel` (`webhook` | `class` in Laravel | `handler` in Node), `status` (`pending` | `delivered` | `failed`), `attempts`, `last_error`, `delivered_at`. The outbox for s.6(6) and s.8(7)(b) (PN-4). Ports that schedule retries in the table (Node) add `next_attempt_at` (not sent before) and `claimed_until` (the sending server's lease); Laravel's queue keeps these itself.
