# @sahmati/widgets

Ready-made privacy UI for India's **DPDP Act, 2023**:

- a consent banner
- consent settings
- a rights-request form
- a whole privacy page

They are framework-free web components with React wrappers. They work with any back end that serves the [Sahmati HTTP API](../../spec/http.md), which is currently:

- **Laravel:** [`sahmati/laravel`](../laravel), using `Route::sahmatiApi()`.
- **Node:** [`@sahmati/node`](../node), using `sahmatiRouter()`.

The script is about 7 KB gzipped and has no dependencies.

## Install

```bash
npm install @sahmati/widgets
```

```ts
import '@sahmati/widgets/register'; // defines the <sahmati-*> elements
```

Without a bundler, the elements register themselves:

```html
<script src="https://cdn.jsdelivr.net/npm/@sahmati/widgets/dist/sahmati-widgets.js" defer></script>
```

## Use

```html
<!-- Cookie / tracking banner. Shows until the person decides; works for guests too. -->
<sahmati-banner api="/api/privacy"></sahmati-banner>

<!-- A whole privacy page for a signed-in person: settings, requests, contact. -->
<sahmati-privacy-centre api="/api/privacy"></sahmati-privacy-centre>

<!-- Or the parts on their own. -->
<sahmati-consents api="/api/privacy"></sahmati-consents>
<sahmati-requests api="/api/privacy"></sahmati-requests>

<!-- Let people change their banner choices later, e.g. from the footer. -->
<button onclick="document.querySelector('sahmati-banner').open()">Privacy choices</button>
```

Set the banner's purposes on the server. In Laravel this is `ui.banner_purposes`; in Node it is the `bannerPurposes` router option.

### React

```tsx
import { ConsentBanner, PrivacyCentre } from '@sahmati/widgets/react';

<ConsentBanner api="/api/privacy" onChange={(state) => state.purposes.some((p) => p.purpose === 'analytics' && p.state === 'granted') && loadAnalytics()} />
<PrivacyCentre api="/api/privacy" />
```

The other wrappers are `ConsentSettings` and `RightsRequests`. Use a ref on `ConsentBanner` to call `open()`. They work with server rendering (Next.js, Remix): the elements never change their own attributes, so hydration matches. In the Next.js App Router, import them from a `'use client'` file. See [`@sahmati/next`](../next).

### Sign-in and tokens

By default the widgets send cookies to your own site (`credentials: 'same-origin'`). If the site uses bearer tokens instead, or the API is on another domain, pass a client:

```ts
import { SahmatiClient } from '@sahmati/widgets';

document.querySelector('sahmati-privacy-centre').client = new SahmatiClient({
  base: 'https://api.yourapp.in/api/privacy',
  headers: () => ({ Authorization: `Bearer ${getToken()}` }),
});
```

For Laravel, the client reads the `XSRF-TOKEN` cookie and sends it back as `X-XSRF-TOKEN`, so CSRF protection keeps working without extra setup.

You can also use the client on its own to build your own screens:

```ts
await client.overview();
await client.setConsent('marketing', 'withdraw');
await client.openRequest('erasure', { message: 'Please delete my account' });
```

## Look and wording

Theme the widgets with CSS custom properties:

```css
sahmati-banner, sahmati-privacy-centre {
  --sahmati-accent: #0b6e4f;
  --sahmati-radius: 4px;
  --sahmati-font: "Inter", sans-serif;
}
```

The available properties are `--sahmati-accent`, `-accent-fg`, `-bg`, `-fg`, `-muted`, `-border`, `-danger`, `-radius`, `-font`, `-font-size`, `-z` and `-banner-width`. For finer control, style the parts:

```css
sahmati-banner::part(button) { text-transform: uppercase; }
```

Every piece of text can be changed, for example to translate it:

```ts
document.querySelector('sahmati-banner').labels = { acceptAll: 'सभी स्वीकार करें', rejectAll: 'सभी अस्वीकार करें' };
```

The full list of labels is in [`src/labels.ts`](src/labels.ts).

## Events

Every element dispatches two events:

- `sahmati:change`, after a save. The detail is the new state.
- `sahmati:error`, when a call fails. The detail is `{ error, message }`.

Both bubble out of the shadow DOM.

## What they do for you

- **No nudging.** Accept and Reject look the same and sit side by side. Nothing is pre-ticked.
- **Withdrawing is as easy as consenting** (s.6(4)). One switch turns a purpose off.
- **The notice is one click away** from every choice. It is shown as plain text and never rendered as HTML.
- **Children's accounts.** Blocked purposes show as unavailable, and missing guardian consent shows the server's reason.
- **Accessibility.** Real labels and `role="switch"`, focus kept across updates, a live region for messages, reduced-motion support, and keyboard use throughout.
- **No caching.** Requests ask the browser not to cache personal answers.

## License

Apache-2.0
