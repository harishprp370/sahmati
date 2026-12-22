# HTTP API (v0)

A small JSON API that each package can serve, so front ends and mobile apps work the same way with any back end. `@sahmati/widgets` uses only this API.

- Laravel serves it with `Route::sahmatiApi()`.
- Node serves it with `sahmatiRouter(sahmati)` from `@sahmati/node/express`.

All paths are relative to a base the app chooses (default `/api/privacy`). Bodies are JSON. Dates are ISO 8601 UTC.

## Who is asking

- **Signed-in endpoints** use the app's own login (session cookie or bearer token). Without a signed-in person they answer `401`.
- **Banner endpoints** also work for guests. A guest is the principal `{type: "visitor", id: <UUID>}`, a random (version 4) UUID kept in the `sahmati_visitor` cookie (HttpOnly, SameSite=Lax, about one year). It must not be time-ordered: ids made in the same millisecond would be guessable neighbours. Other cookie values are ignored and replaced. The cookie is `Secure` when the app is configured so, or when the request came over HTTPS; behind a TLS-terminating proxy that needs the framework's trusted-proxy setting (Express `trust proxy`, Laravel TrustProxies), or Node's `visitorCookie.secure: true`. A signed-in person uses their own principal.
- Who a signed-in person is comes from the app's own user record by a fixed mapping: Laravel uses the model's morph class and key; the Express router defaults to `{type: "user", id: req.user.id}` and reads no other field of the user object (a field such as `type: "premium"` must not change who the person is). Apps with several kinds of user pass their own `principal` function.
- Known limitation (0.x): choices a guest made on the banner stay with the visitor principal. They are not copied to the account when the person signs in, so a signed-in person is asked again. Copying them would mean re-recording consent under another principal without the person acting, which this version does not do.

Cookie-based apps must protect the `POST` endpoints against CSRF:

- Laravel's web middleware reads the token from an `X-XSRF-TOKEN` header that matches the `XSRF-TOKEN` cookie.
- The Express router accepts any `POST` with `Content-Type: application/json`, which a cross-site form cannot send without a CORS preflight. Do not enable CORS for this path with credentials.

## Errors

Clients rely on the status code. Only the `422` body for spec errors has a fixed shape. Other bodies follow the framework's format, and most include a readable `message`.

| Status | When |
|---|---|
| 401 | a signed-in endpoint was called without a person |
| 404 | unknown purpose, request or notice, or a purpose that is not offered |
| 422 | a spec error, as `{"error": "<CODE>", "message": "..."}` (for example `NO_PUBLISHED_NOTICE`, `CHILD_NEEDS_GUARDIAN`), or invalid input |
| 429 | rate limited |

Rate limits (per minute, configurable, and replaceable by the app's own limiter): `POST /requests` 10 per person, `POST /consents/{purpose}` 30 per person, `POST /banner` 30 and `GET /banner` 120 per guest key (the client IP by default, so the app must report the real client IP behind a proxy).

## Endpoints

### `GET /` (signed in): overview

```json
{
  "principal": {"type": "user", "id": "5"},
  "is_child": false,
  "restricted": false,
  "contact": "Privacy Desk, privacy@example.test",
  "consents": [
    {"purpose": "marketing", "name": "Offers", "description": "...", "data_items": ["email"],
     "state": "granted", "allowed": true, "child_blocked": false, "notice_id": "01J..."}
  ],
  "request_types": ["access", "correction", "erasure", "grievance", "nomination"],
  "requests": [ <request summary>, ... ]
}
```

`consents` lists the consent-based purposes the app offers on its privacy page. `state` is `granted`, `denied`, `withdrawn` or `none`. `requests` lists the person's 50 newest requests.

### `POST /consents/{purpose}` (signed in)

Body `{"action": "grant" | "withdraw" | "deny", "notice_id"?: "01J..."}`. Answers with the new overview. A grant cites `notice_id`, the notice the person was shown (from `GET /` or `GET /notice/{purpose}`), when given; it must be a published notice covering the purpose, or the answer is `422 NO_PUBLISHED_NOTICE`. Without it, the purpose's current notice is used.

### `GET /history` (signed in)

A list of consent records, oldest first: `{id, purpose_key, action, actor, source, notice_id, at}`. At most the 500 newest records.

### `POST /requests` (signed in)

Body `{"type", "message"?, "nominee_name"?, "nominee_contact"?}`. A nomination needs both nominee fields. A person with `requests.max_open` requests already open gets `422 TOO_MANY_OPEN_REQUESTS` (R-9). Answers `201` with a request summary. If instant access is on (the default), an `access` request is completed straight away.

Request summary:

```json
{"id": "01J...", "type": "access", "status": "completed", "created_at": "...", "due_at": "...",
 "completed_at": "...", "rejected_reason": null, "downloadable": true}
```

### `GET /requests/{id}` (signed in)

The summary plus `response`, which is `null` while the request is open. For a completed access request, `response.export` is the data bundle. Only the person's own requests are returned; anyone else's gets `404`.

### `GET /notice/{purpose}` (public)

The current notice: `{id, version, locale, purpose_keys, data_items, body, published_at}`. `body` is Markdown written by the app. Clients must not render it as raw HTML.

### `GET /banner` (guest or signed in)

```json
{
  "purposes": [{"purpose": "analytics", "name": "Analytics", "description": "...", "data_items": ["device"],
                "state": "none", "notice_id": "01J..."}],
  "decided": false,
  "withdraw_url": "https://example.test/privacy"
}
```

`decided` is true once every banner purpose has a state other than `none`. An empty `purposes` list means there is no banner to show.

### `POST /banner` (guest or signed in)

Body `{"choice": "accept" | "reject" | "custom", "purposes": ["analytics"], "notice_ids"?: {"analytics": "01J..."}}`. `notice_ids` gives the notice shown for each purpose, as for `POST /consents/{purpose}`. With `custom`, the listed purposes are granted and the other banner purposes are denied. `accept` grants all of them and `reject` denies all of them. The choices are saved all or nothing: every one is checked first (a `422` saves none), then they are written together. Answers with the same shape as `GET /banner`.

Accept and reject must be equally easy. Rule 3 and the Act's consent conditions rule out a design that nudges people towards accepting.
