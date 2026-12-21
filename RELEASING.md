# Releasing

## sahmati/laravel

Packagist reads `composer.json` from a repository root, so `packages/laravel` is mirrored to its own read-only repo by `.github/workflows/split-laravel.yml`.

### One-time setup

1. Create an empty GitHub repo for the mirror, e.g. `harishprp370/sahmati-laravel`, with description "Read-only mirror of packages/laravel. Issues and PRs go to harishprp370/sahmati."
2. Create a **fine-grained token** with only **Contents: read and write** on that mirror repo.
3. In **this** repo → Settings → Secrets and variables → Actions:
   - secret `SPLIT_TOKEN` = the token
   - variable `LARAVEL_SPLIT_REPO` = `harishprp370/sahmati-laravel`
4. Push to `main` (or run the workflow by hand) and check the mirror has the package files at its root.
5. Sign in to packagist.org with GitHub → **Submit** → the mirror's URL. The name comes from `composer.json`: `sahmati/laravel`.
6. On Packagist, turn on the GitHub auto-update hook (Profile → your API token / "GitHub hook sync").

### Each release

1. CI is green on `main`.
2. Move the `unreleased` section in `packages/laravel/CHANGELOG.md` to the version and date, and commit.
3. Tag and push:
   ```bash
   git tag laravel-v0.1.0
   git push origin laravel-v0.1.0
   ```
   The split workflow copies it to the mirror as `v0.1.0`; Packagist picks it up within a minute.
4. Check: `composer require sahmati/laravel:^0.1` in a fresh Laravel app.
5. Create a GitHub release on this repo from the tag, pasting the changelog section.

### Before the first release, check

- [ ] Package name `sahmati/laravel` is free on Packagist (the `sahmati` vendor name is claimed by whoever publishes first).
- [ ] README examples run as written.
- [ ] `composer validate --strict` passes in `packages/laravel`.
- [ ] Demo app works from a fresh clone (`examples/laravel-demo/README.md`).
