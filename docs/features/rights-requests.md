# Rights requests

**Law:** s.11 (access), s.12 (correction, completion, updating, erasure), s.13 (grievance), s.14 (nomination), Rule 9 (contact in every answer), Rule 14 (published response period, at most 90 days).

| Type | What Sahmati does on `complete()` |
|---|---|
| `access` | Exports all registered personal data, consent history, and **who it was shared with** (s.11(1)(b)). Stored encrypted |
| `erasure` | Erases what isn't held, lists what is kept and why, tells processors |
| `correction`, `completion`, `update` | You make the change in your app, then complete the request |
| `grievance` | You answer, then complete it |
| `nomination` | Records a nominee who can act on death or incapacity |

## Lifecycle

`open` → `in_progress` → `completed`, or `rejected` with a reason. Each request has a due date: `requests.response_days`, 30 by default, and config refuses more than 90. Every response includes your contact.

::: code-group
```php [Laravel]
$req = Sahmati::requests()->open($user, 'erasure', identityMethod: 'otp');
Sahmati::requests()->complete($req, by: 'staff:42');
Sahmati::requests()->reject($req, 'unverifiable', 'Shown to the person', by: 'staff:42');
```
```ts [Node]
const req = await sahmati.requests.open(user, 'erasure', 'otp');
await sahmati.requests.complete(req.id, {}, { by: 'staff:42' });
await sahmati.requests.reject(req.id, 'unverifiable', 'Shown to the person', { by: 'staff:42' });
```
:::

- **Identity is yours to check.** Pass the method you used (`session`, `otp`, `document`...); Sahmati records it.
- **Rejecting needs a reason**, including `frivolous` and `unverifiable` (s.15 duties of the person).
- **Erasure restricts at once.** Consent checks say no while it's open. Rejecting lifts the restriction; nothing is erased unless the request completes. An erasure that has started can't be rejected (`ERASURE_STARTED`).
- **Instant access**: you can let access requests answer immediately for signed-in people (`instantAccess`), so they can download their data from the privacy centre.
- **Overdue requests** emit `request.overdue` from the deadlines job. The Laravel staff console lists requests by due date.
- A person can have at most `requests.max_open` open requests (10 by default), so a script can't fill your queue.

## What an access export contains

- Data from every registered source (models, files, other systems).
- Consent history, with notice versions.
- The sharing log: each processor or fiduciary the data went to, what items, for what purpose (`logs.share()`).
- Your contact.
