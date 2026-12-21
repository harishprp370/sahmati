# Sahmati Spec v0.1 (draft)

This spec defines what every Sahmati package (Laravel, Node, later others) must store, do and emit, so all ports behave the same.

| File | What |
|---|---|
| `data-model.md` | Entities, fields, enums, storage rules |
| `behaviour.md` | Rules each port must follow (consent state, guards, requests, retention, breach) |
| `events.md` | Event names and payloads |
| `config.md` | Configuration keys and defaults |
| `schemas/*.json` | JSON Schema (draft 2020-12) for each entity and for config |
| `conformance/` | Test cases every port must pass |

## Words used
**MUST / MUST NOT / SHOULD / MAY** as in RFC 2119.
Law references: "s." = section of the DPDP Act 2023; "Rule" = DPDP Rules 2025.

## Versioning
- The spec uses semver. Packages state which spec version they implement (`sahmati.spec_version`).
- 0.x: breaking changes allowed between minor versions.

## Not legal advice
The spec turns the law into software behaviour as best we understand it. It is not legal advice.
