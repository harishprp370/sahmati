# Processors

**Law:** s.8(1)–(2) (you're responsible for processors, under a contract), s.6(6) (make them stop when consent is withdrawn), s.8(7)(b) (make them erase), Rule 6(1)(f) (security clauses in their contracts).

## The registry

::: code-group
```php [Laravel]
'processors' => [
    'mailer' => [
        'name' => 'Mail Co', 'purposes' => ['marketing'], 'data_items' => ['email'],
        'notify' => ['webhook' => 'https://mailco.example/hooks/privacy', 'secret' => env('MAILCO_WEBHOOK_SECRET')],
    ],
    'payments' => [
        'name' => 'PayCo', 'purposes' => ['billing'],
        'notify' => ['class' => App\Privacy\TellPayCo::class],
    ],
],
```
```ts [Node]
createSahmati({
  db,
  config: { processors: {
    mailer: { name: 'MailCo', purposes: ['marketing'], data_items: ['email'],
      notify: { webhook: 'https://mailco.example/hooks/privacy', secret: process.env.MAILCO_SECRET } },
    crm: { name: 'CRM', purposes: ['marketing'], notify: { handler: 'crm' } },
  } },
  notifiers: { crm: async (n) => crm.forget(n.payload?.identifiers) },
  identify: async (ref) => ({ email: (await users.find(ref.id))?.email }),
});
```
:::

## Notifications

When a person withdraws consent for a purpose a processor serves, it gets `instruction: "stop_processing"`. When a person is erased, every processor gets `instruction: "erase"`.

- **Saved with the change.** The notification is written in the same transaction as the withdrawal or erasure, then sent. A crash can't lose it; the deadlines job sends anything left behind.
- **Retries with backoff**, about 7.5 hours in all. After the last try `processor.notification_failed` fires, and you can retry from code or the Laravel staff console.
- **At least once.** De-duplicate on `delivery_id`.
- **Identifiers** (from `identify`, captured before erasure) are encrypted while waiting and removed once delivered.

## Webhooks

```json
{"event":"consent.withdrawn","delivery_id":"01J...","processor":"mailer",
 "principal":{"type":"user","id":"5"},"identifiers":{"email":"asha@example.com"},
 "data_items":["email"],"purpose":"marketing","instruction":"stop_processing","at":"2027-06-01T10:00:00Z"}
```

Headers: `X-Sahmati-Event`, `X-Sahmati-Delivery`, `X-Sahmati-Timestamp` and `X-Sahmati-Signature: sha256=HMAC_SHA256(secret, timestamp + "." + body)`. Receivers should check the signature and reject old timestamps. A webhook needs a `secret` and an `https://` URL (`http://localhost` is allowed for testing); `validate` reports any that lack them, and unsigned webhooks are never sent.
