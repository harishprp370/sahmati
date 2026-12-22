# Introduction

Sahmati (सहमति, "consent") is a set of open-source packages that help developers build the features India's **Digital Personal Data Protection Act, 2023** and the **DPDP Rules, 2025** ask for. Most of the Rules apply from **13 May 2027**.

It is a library, not a service. Everything runs **inside your app** and is stored **in your own database**, next to the data it protects. Nothing is sent to a third party.

## What you get

| Area | What Sahmati does | Law |
|---|---|---|
| [Purposes and notices](/features/notices) | Declares each reason you process data, with its legal basis. Publishes versioned notices that are checked for the Rule 3 items | s.4–s.7, Rule 3 |
| [Consent](/features/consent) | Append-only ledger of grants, denials and withdrawals, each tied to the notice shown. Route guards that fail closed | s.6 |
| [Children](/features/children) | Consent only through verified guardians. Tracking and ad purposes blocked for children | s.9, Rules 10–12 |
| [Personal data](/features/personal-data) | Knows where each person's data lives: your models, cloud storage, other systems. Encrypts, masks, exports, anonymises | Rule 6 |
| [Rights requests](/features/rights-requests) | Access, correction, erasure, grievance and nomination, with due dates and your contact in every answer | ss.11–14, Rules 9, 14 |
| [Logs, holds, retention](/features/retention) | Processing and sharing logs, the one-year Rule 8(3) hold, legal holds, retention after withdrawal, inactivity erasure | s.8(7)–(8), Rule 8 |
| [Breaches](/features/breaches) | Register with the 72-hour Board deadline, reminders, per-person notices and a report draft | s.8(6), Rule 7 |
| [Re-notice](/features/re-notice) | Notices to people who consented before the Act applied, sent once each | s.5(2) |
| [Processors](/features/processors) | Tells processors to stop or erase, with signed webhooks and retries | s.6(6), s.8(7)(b) |
| [Ready-made UI](/features/ui) | Cookie banner, privacy centre, request forms, staff console | |

## Packages

| Package | For |
|---|---|
| [`sahmati/laravel`](https://github.com/harishprp370/sahmati/tree/main/packages/laravel) | Laravel 11, 12 and 13 on PHP 8.2+. Includes Blade screens and a staff console |
| [`@sahmati/node`](https://github.com/harishprp370/sahmati/tree/main/packages/node) | Node.js 22+ with Kysely (PostgreSQL, MySQL, SQLite). Includes Express middleware and router |
| [`@sahmati/next`](https://github.com/harishprp370/sahmati/tree/main/packages/next) | Next.js App Router, on top of `@sahmati/node` |
| [`@sahmati/widgets`](https://github.com/harishprp370/sahmati/tree/main/packages/widgets) | Web components and React wrappers for the banner and privacy centre. Work with any of the above |

All of them follow one language-neutral [spec](/reference/spec) and pass the same conformance cases, so the rules behave the same in every framework.

## What Sahmati doesn't do

- **Send messages** to people or the Data Protection Board. You send emails, SMS and Board reports; Sahmati records them and reminds you. Processor webhooks are the one thing it sends, if you configure them.
- **Verify identity.** Your app checks who someone is; Sahmati records how.
- **Decide your legal position.** Purposes, legitimate uses, retention periods and exemptions are your call.
- **Act as a Consent Manager** under Rule 4. It's a library, not a registered platform.

## Status

Version 0.2. The packages are tested on every change (PHP 8.2–8.4 with Laravel 11–13, Node 22–26, PostgreSQL, MySQL and SQLite), but the API may still change before 1.0. Feedback is welcome on [GitHub](https://github.com/harishprp370/sahmati/issues).

Next: [DPDP for developers](/guide/dpdp-for-developers), or jump to [Laravel](/guide/laravel), [Node.js](/guide/node) or [Next.js](/guide/next).
