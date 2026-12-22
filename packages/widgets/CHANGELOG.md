# Changelog

## 0.2.1 - 2026-12-22

- Fixed: with server rendering (Next.js, Remix...), `<ConsentBanner />` caused a React hydration error, because the banner set `hidden` on its own element before React hydrated. It no longer changes its own attributes: it shows and hides its shadow content, and a hidden bottom banner no longer leaves a padded strip that blocks clicks. **Changed:** check `banner.visible` instead of `banner.hidden`.

## 0.2.0 - 2026-12-22

First published release (0.1.0 was never published; its notes are below). Works with `@sahmati/node` 0.2.0 and `sahmati/laravel` 0.2.0.

- A grant sends the notice the person was shown: `<sahmati-consents>` passes the purpose's `notice_id` and `<sahmati-banner>` passes `notice_ids`, so the server records that notice even if a newer one was published meanwhile. `SahmatiClient.setConsent(purpose, action, noticeId?)` and `saveBanner(choice, purposes, noticeIds?)` take them as optional arguments.
- Packaging: `prepack` builds `dist/` before `npm pack`/`npm publish`. CommonJS users get CommonJS types (`.d.cts`, split `exports` conditions), checked with publint and are-the-types-wrong in CI. Tag `widgets-v*` publishes to npm with provenance.

## 0.1.0 (not published)

First release, for the HTTP API in spec/http.md (Laravel `Route::sahmatiApi()`, Node `sahmatiRouter()`).

- `<sahmati-banner>`: consent banner for guests and signed-in people. Accept and Reject have equal weight, nothing is pre-ticked, and `open()` reopens it later.
- `<sahmati-consents>`: one switch per purpose. Withdrawing takes one click.
- `<sahmati-requests>`: open rights requests, list them, and download access exports.
- `<sahmati-privacy-centre>`: all of the above plus the contact line, from one API call.
- `SahmatiClient` for building your own screens. It sends Laravel's XSRF token automatically.
- React wrappers in `@sahmati/widgets/react`, plus a script tag build (`dist/sahmati-widgets.js`, about 7 KB gzipped).
- Theming through CSS custom properties and `::part`, with every piece of text overridable.

### Known limitations

- English text only by default. Pass `labels` to translate.
- The notice body is shown as plain text: Markdown is not rendered.
- Tested with happy-dom against the real Node router, and by hand in Chromium against the Laravel demo. Not yet tested in Safari or Firefox.
