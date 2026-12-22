# Repository settings (maintainers)

What protects `main` and the releases. The files in this repo (CODEOWNERS, pinned actions, the
`... passed` checks, the `release` environment in the publish workflows) only work with these
settings switched on. Check them again after adding a maintainer.

## Status (checked 2026-12-22)

Read from GitHub's public API; settings that only admins can see are marked "can't check".

| Item | State |
|---|---|
| `SPLIT_TOKEN` push to the mirror | ✅ works (re-run succeeded) |
| Ruleset `main` | ⚠️ active, but only *Restrict deletions* and *Block force pushes*. Missing: pull request, code owner review, status checks, linear history (section 1) |
| Ruleset `release tags` | ❌ `node-v*`, `widgets-v*` and `next-v*` were typed as **one** pattern (`"node-v*", "widget-v*", next-v*`, with quotes and `widget` misspelt), so those tags are unprotected. Remove it and add the three patterns one by one (section 2) |
| Environment `release` | ❌ no required reviewer, and the deployment list is empty, which blocks **every** deployment: the next release tag would fail. Add the reviewer and the four tag patterns (section 3) |
| Environment `mirror` | ⚠️ no deployment branch rule: any branch could use its secret. Restrict it to `main` (section 3) |
| Repository-level `SPLIT_TOKEN` removed | can't check |
| Actions settings (section 4) | can't check |
| General and security (section 5) | can't check |
| Mirror: Issues, Wiki, Projects off | ❌ all still on |
| Mirror: rulesets | ❌ none |
| Mirror: description | ❌ empty |

## The split token

Fine-grained token `sahmati-split`, Repository access: only `harishprp370/sahmati-laravel`.
Repository permissions:

- **Contents: Read and write** (push the code and tags)
- **Workflows: Read and write** (the mirror receives `.github/workflows/read-only.yml`; GitHub
  refuses any push that adds or changes a workflow file without it)
- Metadata: Read (added automatically)

It expires (yours: 22 Dec 2027). Put a reminder a week before, then regenerate it and update
the `SPLIT_TOKEN` secret in both environments.

## Main repository (`harishprp370/sahmati`)

### 1. Ruleset for `main`

Settings → Rules → Rulesets → New ruleset → New branch ruleset

- Name: `main`. Enforcement status: **Active**.
- Bypass list: **Repository admin** (you), mode **For pull requests only**. You can then merge
  your own pull requests (GitHub never lets you approve your own), but you cannot push to
  `main` directly.
- Target branches: Add target → **Include default branch**.
- Rules:
  - [x] Restrict deletions
  - [x] Require linear history
  - [x] Require a pull request before merging
    - Required approvals: **1**
    - [x] Dismiss stale pull request approvals when new commits are pushed
    - [x] Require review from Code Owners
    - [x] Require approval of the most recent reviewable push
    - [x] Require conversation resolution before merging
    - Allowed merge methods: **Squash** (and Rebase if you like)
  - [x] Require status checks to pass
    - [x] Require branches to be up to date before merging
    - Add checks (they appear once each has run on a pull request):
      `Spec passed`, `Node passed`, `Next.js passed`, `Widgets passed`, `Laravel passed`,
      `Docs passed`
  - [x] Block force pushes

### 2. Ruleset for release tags

New ruleset → New **tag** ruleset

- Name: `release tags`. Enforcement: **Active**. Bypass list: **Repository admin**, mode **Always**.
- Target tags: **Add target → Include by pattern**, once per pattern (four separate entries,
  no quotes or commas): `laravel-v*`, then `node-v*`, then `widgets-v*`, then `next-v*`.
  The list should then show four rows.
- Rules: [x] Restrict creations, [x] Restrict updates, [x] Restrict deletions, [x] Block force pushes.

Only you can then create, move or delete a release tag.

### 3. Environments

Settings → Environments

- **`release`**
  - [x] Required reviewers: you. [x] Prevent self-review: leave **off** while you are the only maintainer.
  - Deployment branches and tags: **Selected branches and tags** → **Add deployment branch or
    tag rule** → Ref type **Tag** → `laravel-v*`. Repeat for `node-v*`, `widgets-v*`, `next-v*`
    (four rules, each with type Tag). An empty list blocks every deployment.
  - Environment secrets: `SPLIT_TOKEN` (the sahmati-laravel token), and later `NPM_TOKEN`.
- **`mirror`**
  - No reviewers (it only keeps the mirror's `main` in step).
  - Deployment branches and tags: **Selected branches and tags** → add rule, Ref type
    **Branch** → `main`.
  - Environment secret: `SPLIT_TOKEN` (same token).
- Then delete the repository-level secret `SPLIT_TOKEN` (Settings → Secrets and variables →
  Actions → Repository secrets), so only those two environments can read it. Keep the variable
  `LARAVEL_SPLIT_REPO` where it is.

### 4. Actions

Settings → Actions → General

- Actions permissions: **Allow harishprp370, and select non-harishprp370, actions** →
  [x] Allow actions created by GitHub, and add `shivammathur/setup-php@*`.
  [x] Require actions to be pinned to a full-length commit SHA (if shown).
- Fork pull request workflows from outside collaborators:
  **Require approval for all external contributors**.
- Workflow permissions: **Read repository contents and packages permissions**.
  [ ] Allow GitHub Actions to create and approve pull requests: **off**.

### 5. General and security

Settings → General

- Pull Requests: allow **squash merging** (and rebase); turn off merge commits to match the
  linear-history rule. [x] Automatically delete head branches.
- Features: Issues on, Discussions optional, Wiki off.

Settings → Code security

- [x] Private vulnerability reporting (SECURITY.md points to it)
- [x] Dependabot alerts, [x] Dependabot security updates
- [x] Secret scanning, [x] Push protection
- Code scanning (CodeQL): **Default setup**, optional

Settings → Collaborators: give anyone else **Triage** (labels, close issues) or **Write**,
never **Admin**, unless they are a co-maintainer.

## Mirror (`harishprp370/sahmati-laravel`)

It only receives what the split workflow pushes.

- Settings → General → Features: Issues **off**, Wiki **off**, Projects **off**,
  Discussions **off**.
- Description: `Read-only mirror of packages/laravel from harishprp370/sahmati (for Packagist)`.
- Settings → Rules → Rulesets → New branch ruleset `all`: Active, target **All branches**,
  bypass **Repository admin, Always**; rules: Restrict creations, Restrict updates,
  Restrict deletions, Block force pushes. Your token pushes as you (an admin), so the split
  still works; nobody else can push.
- Same as a tag ruleset `all tags` (target all tags, same rules and bypass).
- Settings → Actions → General → Workflow permissions: **Read and write** is not needed;
  leave **Read**. The `Read-only mirror` workflow asks for `pull-requests: write` itself and
  closes any pull request opened there with a pointer to the main repository.

## Releasing

See RELEASING.md. A tag push now waits in Actions for **Review deployments → Approve** on the
`release` environment before anything is published.
