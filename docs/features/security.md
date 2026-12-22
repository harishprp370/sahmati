# Security

**Law:** s.8(5) and Rule 6 require reasonable security safeguards, including encryption or masking, access control, access logs kept for a year, backups, and security terms in processor contracts. Failing to take them can cost up to ₹250 crore.

Sahmati helps with the records and with protecting what it stores itself. Securing your servers, accounts and code is still yours.

## What Sahmati stores safely

- **Access exports and request responses** are encrypted at rest: AES-256-GCM in Node (key from `encryptionKey`, with rotation through `previousEncryptionKeys` and `requests.reencrypt()`), Laravel's encrypted casts with `APP_KEY` (rotation via `APP_PREVIOUS_KEYS`).
- **Processor identifiers** waiting to be sent are encrypted, and removed once delivered.
- **Consent records and notices are append-only**: the API offers no update or delete.
- A lost key doesn't break anything: unreadable values are reported as `unreadable`, and erasure still overwrites them.

## The HTTP API

- **JSON-only POSTs** with a 16 KB limit, which blocks plain cross-site form posts. Don't enable credentialed CORS on the privacy path.
- **Rate limits** per minute for requests, consents, banner answers and reads. The built-in limiter is per process; plug in a shared one (Redis) on several servers.
- **Visitor cookies** hold a random UUID, HttpOnly, SameSite=Lax, Secure over HTTPS.
- **`Cache-Control: no-store`** on every answer.
- People only see their own requests and exports.
- The principal comes from **your** session, by id only, so a field like `role` on the user object can't change who someone is.

## Your part

- Encrypt or mask personal fields (`'phone' => 'encrypt|mask'` in Laravel).
- Log access to personal data (`Sahmati::log()` / `sahmati.log()`), which Rule 6 asks you to keep for a year.
- Keep backups, restrict staff access (`Gate::define('sahmati.admin', ...)`), and record which processor contracts have security clauses.

Found a vulnerability? Please follow the [security policy](https://github.com/harishprp370/sahmati/blob/main/SECURITY.md) instead of opening an issue.
