# Logs, holds and retention

**Law:** Rule 6(1)(c), (e) (access logs, kept a year), Rule 8(3) (keep data, traffic data and logs at least a year), s.8(7) (erase when the purpose ends or consent is withdrawn, unless a law requires keeping it), s.8(8) and Third Schedule (inactivity).

## Logs

::: code-group
```php [Laravel]
Sahmati::log($user, 'update', 'account', "orders/{$order->id}");
Sahmati::logs()->share($user, 'mailer', ['email'], 'marketing');   // shows in access exports
```
```ts [Node]
await sahmati.log(user, 'update', { purpose: 'account', resource: `orders/${order.id}`, actor: 'staff:42' });
await sahmati.logs.share(user, 'mailer', ['email'], 'marketing');
```
:::

Every processing log puts a **one-year hold** on the resource it names (Rule 8(3)), so erasure keeps it until the year is up.

## Holds

A hold says "keep this, because a law says so, until this date". Erasure skips held items and the retention job erases them when the hold ends.

::: code-group
```php [Laravel]
Sahmati::holds()->add($user, 'legal', 'GST Act s.36', now()->addYears(6), ['purpose:billing']);
```
```ts [Node]
await sahmati.holds.add(user, 'legal', { law_ref: 'Income Tax Act s.44AA', until: '2033-03-31' });
```
:::

A hold can name items (`orders/123`, `disk:s3/invoices/5.pdf`) or purposes (`purpose:billing`), which then keep running during an erasure restriction.

## The retention job

Run it daily (`sahmati:retention` / `sahmati.retention.run()`). It:

1. **Erases data whose holds have ended** for people who asked for erasure, then marks them anonymised.
2. Emits **`retention.due`** once when a withdrawn purpose's `retention_days` have passed. Delete the data used only for that purpose.
3. Runs the optional **inactivity rule**.

## Inactivity erasure (Third Schedule)

Only for large e-commerce entities, online gaming intermediaries and social media intermediaries (2 crore / 50 lakh / 2 crore registered users). After 3 years without the person approaching you, warn them at least 48 hours ahead, then erase unless they come back.

```php
'retention' => ['inactivity' => ['enabled' => true, 'class' => 'ecommerce', 'period_days' => 1095, 'notice_hours' => 48]],
```

Record activity with `Sahmati::principals()->touch($user)`, `trackActivity()` (Express, Next.js) or `sahmati.principals.touch(user)`. The warning is the `principal.inactivity_notice` event: send it yourself.
