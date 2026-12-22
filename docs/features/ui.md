# Ready-made UI

You don't have to build privacy screens from scratch. Every package ships the same set, speaking the same [HTTP API](/reference/http-api).

| Screen | Laravel (Blade) | Any framework (`@sahmati/widgets`) |
|---|---|---|
| Cookie / tracking banner | `<x-sahmati::banner />` | `<sahmati-banner>` / `<ConsentBanner>` |
| Sign-up consent choices | `<x-sahmati::consent-form>` | your own form + `consents.grant()` |
| Privacy centre: uses on/off, history, requests, download | `/privacy` | `<sahmati-privacy-centre>` / `<PrivacyCentre>` |
| Consent settings only | | `<sahmati-consents>` / `<ConsentSettings>` |
| Rights request form only | | `<sahmati-requests>` / `<RightsRequests>` |
| Staff console: requests, holds, breaches, Board report, processors | `/privacy-admin` | |

## Widgets

```bash
npm install @sahmati/widgets
```

```html
<script type="module">import '@sahmati/widgets/register';</script>

<sahmati-banner api="/api/privacy"></sahmati-banner>
<sahmati-privacy-centre api="/api/privacy"></sahmati-privacy-centre>
```

```tsx
import { ConsentBanner, PrivacyCentre } from '@sahmati/widgets/react';

<ConsentBanner api="/api/privacy" />
<PrivacyCentre api="/api/privacy" />
```

They are dependency-free web components (about 7 KB gzipped), with React wrappers that work with server rendering. In the Next.js App Router, import them from a `'use client'` file.

The back end is whichever package you use: `Route::sahmatiApi()` (Laravel), `sahmatiRouter()` (Express) or `createRouteHandlers()` (Next.js).

## The banner

- **Accept and Reject have equal weight**: same size, same style, side by side.
- Purposes start **off**. "Choose" lets people pick each one.
- Works for **guests**, using a random visitor cookie (HttpOnly, SameSite=Lax, Secure over HTTPS).
- Choose which purposes it covers on the server (`ui.banner_purposes` / `bannerPurposes`).
- Reopen it from your footer: `document.querySelector('sahmati-banner').open()`.
- Load analytics only after consent: listen for its `sahmati:change` event (or React `onChange`).

## Styling

Widgets use shadow DOM and expose CSS custom properties and `::part()` selectors. Blade views use CSS variables too (`--sahmati-accent`, `--sahmati-radius`), and can be published and edited.
