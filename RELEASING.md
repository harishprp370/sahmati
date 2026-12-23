# Releasing

Each package is released on its own, from a tag: `laravel-v*`, `node-v*` or `widgets-v*`.

## sahmati/laravel

Packagist reads `composer.json` from a repository root, so `packages/laravel` is mirrored to its own read-only repo by `.github/workflows/split-laravel.yml`.

### One-time setup

1. Create an empty GitHub repo for the mirror, e.g. `harishprp370/sahmati-laravel`, with description "Read-only mirror of packages/laravel. Issues and PRs go to harishprp370/sahmati."
2. Create a **fine-grained token** with only **Contents: read and write** on that mirror repo.
3. In **this** repo → Settings → Secrets and variables → Actions:
   - secret `SPLIT_TOKEN` = the token, as an **environment** secret of `mirror` and `release` (see `.github/SETUP.md`)
   - variable `LARAVEL_SPLIT_REPO` = `harishprp370/sahmati-laravel`
4. Push to `main` (or run the workflow by hand) and check the mirror has the package files at its root.
5. Sign in to packagist.org with GitHub → **Submit** → the mirror's URL. The name comes from `composer.json`: `sahmati/laravel`.
6. On Packagist, turn on the GitHub auto-update hook (Profile → your API token / "GitHub hook sync").

### Each release

1. CI is green on `main`.
2. Move the `unreleased` section in `packages/laravel/CHANGELOG.md` to the version and date, and commit.
3. Tag and push:
   ```bash
   git tag laravel-v0.2.1
   git push origin laravel-v0.2.1
   ```
   The split workflow copies it to the mirror as `v0.2.1`; Packagist picks it up within a minute.
4. Check: `composer require sahmati/laravel:^0.2` in a fresh Laravel app.
5. Create a GitHub release on this repo from the tag, pasting the changelog section.

### Before the first release, check

- [ ] Package name `sahmati/laravel` is free on Packagist (the `sahmati` vendor name is claimed by whoever publishes first).
- [ ] README examples run as written.
- [ ] `composer validate --strict` passes in `packages/laravel`.
- [ ] Demo app works from a fresh clone (`examples/laravel-demo/README.md`).

## @sahmati/node, @sahmati/widgets and @sahmati/next (npm)

`.github/workflows/publish-npm.yml` publishes from tags through npm [Trusted Publishing](https://docs.npmjs.com/trusted-publishers), with provenance and without a stored token. `dist/` is not committed; `npm pack` and `npm publish` build it first (`prepack`).

### One-time setup

1. Create the `sahmati` organisation (scope) on npmjs.com, or check you own it.
2. Turn on two-factor authentication for your npm account.
3. **Create each package with one manual upload.** npm only lets you set up Trusted Publishing for a package that exists. Upload a prerelease, so that the real version is built and published by CI: `npm login`, then `npm publish <tarball> --access public --tag rc`.
4. **Add the trusted publisher** on npmjs.com, for each package: Settings → Trusted publishing → GitHub Actions. Fields are case-sensitive, and npm doesn't check them when you save:
   - Organization or user: `harishprp370`
   - Repository: `sahmati`
   - Workflow filename: `publish-npm.yml`
   - Environment name: `release`
   - Allowed actions: allow `npm publish`

   Do this just before a release: npm drops a trusted publisher that hasn't published within 2 days of being added.
5. After the first successful release from CI: package Settings → Publishing access → **Require two-factor authentication and disallow tokens**.

There is no npm token, in GitHub or anywhere else. Don't create one.

### Each release

1. CI is green on `main` (Node and Widgets tests, including the database jobs, the lowest-peers job and the packed-tarball check).
2. Set `version` in `packages/node/package.json` (or `packages/widgets/package.json`), run `npm install` there to update the lock file, move the `Unreleased` section of its `CHANGELOG.md` to the version and date, and commit.
3. Check the package locally: `npm run lint:package` (publint and are-the-types-wrong on the packed tarball).
4. Tag and push; the tag's version must match `package.json`:
   ```bash
   git tag node-v0.2.1        # or widgets-v0.2.1
   git push origin node-v0.2.1
   ```
5. Check: `npm view @sahmati/node version`, then install it in a fresh app (ESM and `require()`).
6. Create a GitHub release from the tag, pasting the changelog section.

Release `@sahmati/node` before a `@sahmati/widgets` or `@sahmati/next` release that needs something new from it. Tags: `node-v*`, `widgets-v*`, `next-v*`.

### Before the first release, check

- [ ] The names `@sahmati/node`, `@sahmati/widgets` and `@sahmati/next` are free (or the scope is yours).
- [ ] `npm pack --dry-run` lists only `dist`, `README.md`, `CHANGELOG.md`, `LICENSE` and `package.json`.
- [ ] README examples run as written.

## Approving a release

Every release tag waits for approval: open the run in Actions, **Review deployments**, tick `release`, **Approve and deploy**. Nothing is published before that. Only admins can push release tags (tag ruleset in `.github/SETUP.md`).
