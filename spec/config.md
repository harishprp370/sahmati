# Configuration

| Key | Type | Default | Notes |
|---|---|---|---|
| `spec_version` | string | `0.2.1` | Read-only |
| `contact` | string | required | DPO / contact person (Rule 9) |
| `urls.withdraw`, `urls.rights` | string | required | Used in notices (Rule 3(c)) |
| `complaint_info` | string | text about the Data Protection Board | Rule 3(c)(iii) |
| `locale` | string | `en` | |
| `purposes` | map key → purpose | `{}` | See data model. Keys are lowercase letters, digits and `_`, starting with a letter; every purpose needs `name`, `description` (Rule 3(b)(ii)) and at least one data item |
| `processors` | map key → processor | `{}` | `name`, `purposes[]`, `data_items[]`, and optional `notify`: `{webhook, secret, headers?, timeout?}` (webhook: `https://`, or `http://` to localhost only; `secret` required, PN-1) or a port channel (Laravel `class`, Node `handler`) — exactly one (PN-1) |
| `consent.on_failure` | `closed` \| `cache` \| `open` | `closed` | G-3 |
| `consent.cache_ttl_seconds` | int | 60 | |
| `consent.record_retention_years` | int | 7 | D-026. Not used yet in 0.x |
| `children.age_threshold` | int 1–18 | 18 | s.2(f), s.9(5). Not used yet in 0.x |
| `requests.response_days` | int 1–90 | 30 | R-1 |
| `requests.export_days` | int ≥ 1 | 30 | H-8: days an access export is kept |
| `requests.max_open` | int ≥ 1 | 10 | R-9: open requests per principal |
| `retention.log_hold_days` | int ≥ 365 | 365 | Rule 8(3) |
| `retention.prune_after_days` | int ≥ `log_hold_days` \| null | null | H-9: delete old logs and closed records; null keeps them |
| `retention.inactivity.enabled` | bool | false | Rule 8 |
| `retention.inactivity.class` | `ecommerce` \| `gaming` \| `social_media` \| null | null | Third Schedule. Not used yet in 0.x |
| `retention.inactivity.period_days` | int ≥ 1 | 1095 | 3 years |
| `retention.inactivity.notice_hours` | int ≥ 48 | 48 | |
| `retention.rules_commencement` | date `YYYY-MM-DD` | `2027-05-13` | Period start floor; must be a real date |
| `breach.report_hours` | int | 72 | |
| `erasure.mode` | `anonymise` \| `delete` | `anonymise` | D-025 |
| `table_prefix` | string of letters, digits and `_` | `sahmati_` | Prefix for Sahmati's tables |
| `tenancy.enabled` | bool | false | D-036. Reserved: not implemented in 0.x; every query must be scoped by tenant before this can be turned on. |
