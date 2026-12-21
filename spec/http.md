# HTTP API (v0)

A small JSON API that each package can serve, so front ends and mobile apps work the same way with any back end. `@sahmati/widgets` uses only this API.

- Laravel serves it with `Route::sahmatiApi()`.
- Node serves it with `sahmatiRouter(sahmati)` from `@sahmati/node/express`.

All paths are relative to a base the app chooses (default `/api/privacy`). Bodies are JSON. Dates are ISO 8601 UTC.

## Who is asking

- **Signed-in endpoints** use the app's own login (session cookie or bearer token). Without a signed-in person they answer `401`.
- **Banner endpoints** also work for guests. A guest is the principal `{type: "visitor", id: <ULID>}`, kept in the `sahmati_visitor` cookie (HttpOnly, SameSite=Lax, about one year). A signed-in person uses their own principal.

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

`consents` lists the consent-based purposes the app offers on its privacy page. `state` is `granted`, `denied`, `withdrawn` or `none`.

### `POST /consents/{purpose}` (signed in)

Body `{"action": "grant" | "withdraw" | "deny"}`. Answers with the new overview. A grant uses the purpose's current notice.

### `GET /history` (signed in)

A list of consent records, oldest first: `{id, purpose_key, action, actor, source, notice_id, at}`.

### `POST /requests` (signed in)

Body `{"type", "message"?, "nominee_name"?, "nominee_contact"?}`. A nomination needs both nominee fields. Answers `201` with a request summary. If instant access is on (the default), an `access` request is completed straight away.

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

Body `{"choice": "accept" | "reject" | "custom", "purposes": ["analytics"]}`. With `custom`, the listed purposes are granted and the other banner purposes are denied. `accept` grants all of them and `reject` denies all of them. Answers with the same shape as `GET /banner`.

Accept and reject must be equally easy. Rule 3 and the Act's consent conditions rule out a design that nudges people towards accepting.
