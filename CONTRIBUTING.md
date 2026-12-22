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

## Node package

```bash
cd packages/node
npm ci
npm run typecheck
npm test
npm run build
npm run lint:package   # publint and are-the-types-wrong on the packed tarball
```

Tests run on in-memory SQLite (`node:sqlite`). To run them on a real server, set `SAHMATI_TEST_DB=postgres` or `mysql` and `SAHMATI_TEST_DB_URL` (see `tests/sqlite.ts`). CI runs Node 22, 24 and 26, PostgreSQL 17, MySQL 8.4, and the lowest supported peers (Kysely 0.27, Express 4.18).

## Widgets package

```bash
cd packages/node && npm ci      # the widget tests start the Node router
cd ../widgets
npm ci
npm run typecheck
npm test
npm run lint:package
```

## Next.js package

```bash
cd packages/node && npm ci && npm run build   # @sahmati/next uses the built Node package
cd ../next
npm ci
npm run typecheck
npm test
npm run lint:package
```

## Spec

```bash
cd spec
npm ci
npm test   # schemas compile, base config and every conformance case are valid
```

Both packages also check the records they store against `spec/schemas` in their own test suites, so a schema change fails there if a package doesn't match.

## Docs

```bash
cd docs
npm ci
npm run dev   # http://localhost:5180/sahmati/
```

The reference pages include the spec files directly; edit `spec/`, not the copies.

Releases are described in [RELEASING.md](RELEASING.md).

## Pull requests

By taking part you agree to the [code of conduct](CODE_OF_CONDUCT.md).


- One change per PR, with tests.
- Say which rule or section of the DPDP Act/Rules a change relates to, if any.
- Plain, short wording in docs and UI text; the people reading privacy screens aren't lawyers.
- Sahmati is not legal advice; please don't add wording that claims compliance.
