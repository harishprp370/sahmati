# Concepts

A few words come up on every page. They follow the Act, so they may differ from what your app calls things.

## Data Principal (person)

The person the data is about (s.2(j)). For a child or a person with a disability, their parent or lawful guardian acts as the Data Principal too.

In Sahmati a person is a **principal ref**: a `type` and an `id`, such as `{ type: 'user', id: 42 }`. Use the id only, never a field the person or your app can change. A guest who answers the cookie banner gets a `visitor` principal, keyed by a random cookie.

## Data Fiduciary and Data Processor

You are the **Data Fiduciary**: you decide why and how personal data is processed. A **Data Processor** processes it for you: your mail provider, payment gateway, analytics, CRM. You stay responsible for what processors do (s.8(1)), so Sahmati keeps a [processor registry](/features/processors) and tells them when someone withdraws consent or is erased.

## Purpose and basis

A **purpose** is one reason you process personal data: "Your account", "Newsletter", "Personalised ads". Each purpose declares:

- its **basis**: `consent`, or `legitimate_use` with one of the s.7 reasons (for example `voluntary`, `employment`, `legal_obligation`);
- its **data items** (s.6(1): only what the purpose needs), which feed the notice;
- optional `retention_days` after withdrawal and `child_blocked` (s.9(3)).

## Notice

What you show before asking for consent (s.5, Rule 3): what data, for what, and how to withdraw, use rights and complain to the Board. Notices are **versioned and never edited**. Every consent points to the exact version shown, which is how you prove it later (s.6(10)).

## Consent record

One row in an **append-only ledger**: granted, denied or withdrawn, with the notice version, source, time, IP and user agent. The current state of a consent is the latest record. Records are never updated or deleted.

## Restriction, holds and erasure

When someone asks for erasure, processing is **restricted** at once. Some data can't be erased yet:

- **The one-year hold** (Rule 8(3)): processing logs, and the data they point at, are kept for a year.
- **Legal holds**: another law requires you to keep it (GST, Income Tax, KYC), until a date.

Sahmati erases what isn't held, lists what it kept and why, and erases the rest when each hold ends. Each item is erased once.

## Rights request

A person's request to access, correct, complete, update or erase their data, to raise a grievance, or to nominate someone (ss.11–14). Each has a due date (your published period, at most 90 days, Rule 14), a state (`open`, `in_progress`, `completed`, `rejected`) and a response that always includes your contact (Rule 9).

## Events

Sahmati emits an event after each change (`consent.withdrawn`, `request.overdue`, `breach.report_due_soon`...). You listen for them to send emails, call processors, page someone. See the [event list](/reference/events).

## The spec

Behaviour is written down once, in a language-neutral [spec](/reference/spec), with conformance cases every package must pass. When the docs say "the rules", they mean the spec.
