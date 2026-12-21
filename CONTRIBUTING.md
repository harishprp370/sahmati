# Contributing

Thanks for helping. A few things make reviews quick.

## How the repo works

- `spec/` defines behaviour for every language: data model, rules (C-1, R-2, ...), events, config, and JSON **conformance cases**.
- `packages/<name>` holds one native package per ecosystem. Each must pass every conformance case.
- `examples/` holds demo apps.

If you change how something behaves, change the spec and add or adjust a conformance case **first**, then the packages.

## Laravel package

```bash
cd packages/laravel
composer install
composer test
```

Tests run on in-memory SQLite. CI runs PHP 8.2–8.4 with Laravel 11, 12 and 13.

## Pull requests

- One change per PR, with tests.
- Say which rule or section of the DPDP Act/Rules a change relates to, if any.
- Plain, short wording in docs and UI text; the people reading privacy screens aren't lawyers.
- Sahmati is not legal advice; please don't add wording that claims compliance.
