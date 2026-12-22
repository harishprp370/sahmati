# Conformance suite

Every Sahmati port MUST pass every case in `cases/`. Each port writes a small **runner** that maps the operations below to its own API, runs the steps in order against a fresh database, and checks each `expect`.

## Case file format
```json
{
  "id": "consent-001",
  "rules": ["C-2", "C-3"],
  "title": "Grant uses the current notice",
  "config": { "...": "merged over base.json" },
  "steps": [
    { "op": "notice.publish", "args": { "purpose_keys": ["marketing"] }, "save": "n1" },
    { "op": "consent.grant", "args": { "principal": "u1", "purpose": "marketing" },
      "expect": { "ok": true, "record": { "action": "grant", "notice_id": "$n1.id" } } }
  ]
}
```
- `config` is merged over `base.json` (deep merge, arrays replaced).
- `save` stores the step result under a name; `$name.field` refers to it later.
- `principal` strings are shorthand for `{ "type": "user", "id": "<string>" }`.
- `expect.ok: false` with `expect.error` = an error code (below).
- `expect.events` = events emitted by this step, in order (names only, or objects for partial match).
- Objects in `expect` are **partial matches**: listed fields must be equal, others are ignored.
- Every runner registers one test **data source** named `records`, for principal type `user` only. It holds the resources added with `data.add`; it exports them, and its erase handler removes and returns each resource the skip check does not skip (held, or already erased). Adding a resource again after it was erased models data that came back.
- Time is controlled by `clock.set` / `clock.advance`; ports must use an injectable clock.

## Operations
| Op | Args | Result |
|---|---|---|
| `clock.set` | `at` (ISO) | — |
| `clock.advance` | `hours` \| `days` | — |
| `principal.set` | `principal`, `is_child?`, `last_activity_at?` | state |
| `principal.touch` | `principal` | state (activity now, notice cleared) |
| `data.add` | `principal`, `resource` | — (adds a resource to the test data source) |
| `notice.publish` | `purpose_keys`, overrides? | notice |
| `consent.grant` / `consent.deny` | `principal`, `purpose`, `actor?`, `actor_ref?`, `notice_id?` | record |
| `consent.withdraw` | `principal`, `purpose` | record \| null |
| `consent.has` | `principal`, `purpose` | `value: bool` |
| `consent.state` | `principal`, `purpose` | `value: granted \| denied \| withdrawn \| none` |
| `guardian.add` | `principal`, `guardian`, `kind`, `verification_method`, `verified` | guardian |
| `request.open` | `principal`, `type`, `identity_method` | request |
| `request.complete` | `request` (id) | request |
| `request.reject` | `request`, `reason` | request |
| `log.process` | `principal`, `action`, `purpose`, `resource` | log |
| `hold.add` | `principal`, `kind`, `law_ref`, `until` | hold |
| `hold.release` | `hold` (id) | hold (`until` = now) |
| `jobs.deadlines` | — | events |
| `jobs.retention` | — | events |
| `breach.record` | breach fields | breach |
| `breach.report` | `breach` (id) | breach (`status` = reported) |
| `breach.close` | `breach` (id) | breach (`status` = closed) |
| `config.validate` | — | ok / error |

## Error codes
`NO_PUBLISHED_NOTICE`, `NOTICE_INCOMPLETE`, `NOT_CONSENT_BASED`, `CHILD_NEEDS_GUARDIAN`, `CHILD_BLOCKED_PURPOSE`, `REJECT_NEEDS_REASON`, `INVALID_CONFIG`, `NOTIFICATION_INCOMPLETE`, `REQUEST_CLOSED`, `NO_ERASURE_SOURCE`, `TOO_MANY_OPEN_REQUESTS`, `ERASURE_ALREADY_OPEN`, `BREACH_STATE`, `ERASURE_STARTED`, `NOT_FOUND`.
