# Sahmati (सहमति)

**DPDP Act building blocks that live inside your app.**

Sahmati ("consent" in Hindi) helps developers build what India's Digital Personal Data Protection Act, 2023 and DPDP Rules, 2025 ask of an app: notices, consent, rights requests, retention, logs and breach records. Install a package, run migrations, and the records live in your own database. No extra service to run.

**Docs:** [harishprp370.github.io/sahmati](https://harishprp370.github.io/sahmati/), with quickstarts for Laravel, Node.js and Next.js, and [DPDP for developers](https://harishprp370.github.io/sahmati/guide/dpdp-for-developers), a plain-language tour of what the law asks of your software.

> **Not legal advice.** Sahmati turns the law into software behaviour as best we understand it. Check your obligations with a qualified professional.

## Packages

| Package | Status |
|---|---|
| [`sahmati/laravel`](packages/laravel) | 0.x, early. All spec modules implemented and tested. [Demo app](examples/laravel-demo) |
| [`@sahmati/node`](packages/node) | 0.x, early. Core spec implemented, passes all conformance cases. Kysely + Express |
| [`@sahmati/next`](packages/next) | 0.x, early. Next.js App Router route handlers, consent checks, activity tracking. [Demo app](examples/next-demo) |
| [`@sahmati/widgets`](packages/widgets) | 0.x, early. Banner, consent settings, rights requests, privacy centre. Web components + React; ~7 KB gzipped |

## What it covers

| Module | Law |
|---|---|
| Purposes and versioned notices with required fields | s.5, Rule 3 |
| Append-only consent ledger tied to the exact notice shown | s.6, s.6(10) |
| Route guards; children's consent through verified guardians; tracking/ads blocked for children | s.6, s.9, Rules 10–11 |
| Rights requests: access (with sharing log), correction, erasure, grievance, nomination; deadlines | ss.11–14, Rules 9, 14 |
| Personal data: encrypt, mask, export, anonymise | Rule 6 |
| Processing and sharing logs; one-year log hold; legal holds | Rule 6, Rule 8(3), s.8(7) |
| Retention: purpose retention, inactivity erasure with 48h warning | s.8(7)–(8), Rule 8, Third Schedule |
| Breach register: 72h Board report, per-person notices, report draft | s.8(6), Rule 7 |
| Re-notice for consents taken before the law | s.5(2) |

## How it's built

- [`spec/`](spec): a language-neutral spec (data model, behaviour rules, events, config) and a **conformance suite** of JSON test cases. Every package must pass the same cases, so all languages behave the same.
- [`packages/`](packages): one native package per ecosystem.
- [`docs/`](docs): the documentation site (VitePress). `cd docs && npm install && npm run dev`.

## Timeline
Most DPDP Rules apply from **13 May 2027**.

## License
[Apache-2.0](LICENSE)
