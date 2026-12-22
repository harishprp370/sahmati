# Security policy

Sahmati handles personal data, so security reports are taken seriously.

## Reporting a vulnerability

Please **don't open a public issue**. Use GitHub's private reporting instead: **Security → Report a vulnerability** on this repository.

Include what you found, how to reproduce it, and which package and version are affected. You'll get an acknowledgement within 7 days. We'll agree on a fix and disclosure date with you, and credit you unless you'd rather not be named.

## Supported versions

| Package | Supported |
|---|---|
| `sahmati/laravel` 0.2.x | Yes |
| `@sahmati/node` 0.2.x | Yes |
| `@sahmati/next` 0.2.x | Yes |
| `@sahmati/widgets` 0.2.x | Yes |
| Anything older | No: please upgrade |

Before 1.0, fixes go into the latest minor version only.

## Scope

In scope: the packages, the HTTP API they serve, the widgets, and the spec where following it would make an app unsafe. Out of scope: the demo apps in `examples/` (they use a fake sign-in on purpose), and problems that need an attacker to already control the app's code, config or database.
