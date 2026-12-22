# Purposes and notices

**Law:** s.4 (lawful purpose), s.5 (notice), s.6(1) (only necessary data), s.7 (legitimate uses), Rule 3 (what a notice contains).

## Purposes

Every reason you process personal data is a purpose with a legal basis. Purposes that rely on consent need a notice and a consent record; legitimate uses (s.7) don't.

| `legitimate_use` | Act |
|---|---|
| `voluntary` | s.7(a): data the person gave for a purpose and didn't object to |
| `state_benefit`, `state_function` | s.7(b), (c) |
| `legal_obligation`, `court_order` | s.7(d), (e) |
| `medical_emergency`, `public_health`, `disaster` | s.7(f)–(h) |
| `employment` | s.7(i) |

::: code-group
```php [Laravel: config/sahmati.php]
'purposes' => [
    'marketing' => [
        'name' => 'Newsletter',
        'basis' => 'consent',
        'data_items' => ['email'],
        'description' => 'Send you our newsletter.',
        'retention_days' => 30,     // after withdrawal
    ],
    'ads_tracking' => [
        'name' => 'Personalised ads',
        'basis' => 'consent',
        'data_items' => ['browsing history'],
        'description' => 'Show ads based on what you view.',
        'child_blocked' => true,    // s.9(3)
    ],
],
```
```ts [Node]
createSahmati({ db, config: { purposes: {
  marketing: {
    name: 'Newsletter', basis: 'consent', data_items: ['email'],
    description: 'Send you our newsletter.', retention_days: 30,
  },
  ads_tracking: {
    name: 'Personalised ads', basis: 'consent', data_items: ['browsing history'],
    description: 'Show ads based on what you view.', child_blocked: true,
  },
} } });
```
:::

## Notices

Publishing a notice creates a new **version**. It is never edited: a change means a new version, and older consents keep pointing to the one they were given against.

::: code-group
```php [Laravel]
$notice = Sahmati::notices()->publish(['account', 'marketing']);
Sahmati::notices()->current('marketing')->body;   // show before asking
```
```ts [Node]
const notice = await sahmati.notices.publish(['account', 'marketing']);
const current = await sahmati.notices.current('marketing');
```
:::

Publishing fails with `NOTICE_INCOMPLETE` if a Rule 3 item is missing:

- an itemised list of the personal data (from `data_items`);
- the purposes, and what they enable;
- how to withdraw consent (`urls.withdraw`);
- how to exercise rights (`urls.rights`);
- how to complain to the Data Protection Board.

Granting consent needs a published notice (`NO_PUBLISHED_NOTICE`). Over HTTP, `GET /notice/{purpose}` returns the current notice; the widgets show it before asking.

::: tip Languages
The Act lets people choose English or any language in the Eighth Schedule (s.5(3), s.6(3)). Publish notices in the languages your users read.
:::
