# Breaches

**Law:** s.8(6), Rule 7. A personal data breach includes loss of access, not only leaks (s.2(u)).

- **Tell each affected person** without delay: what happened, likely consequences, what you're doing, what they can do, and who to contact (Rule 7(1)).
- **Tell the Board without delay**, then send a **detailed report within 72 hours** of becoming aware, unless the Board allows longer (Rule 7(2)).

## The register

::: code-group
```php [Laravel]
$breach = Sahmati::breaches()->record([
    'kind' => 'confidentiality',          // or integrity, availability
    'description' => 'Backup bucket was public',
    'aware_at' => $whenYouFoundOut,       // report due 72h after this
]);
Sahmati::breaches()->markInitialNotice($breach);
Sahmati::breaches()->notify($breach, $user, 'email', [
    'description' => '...', 'consequences' => '...', 'mitigation' => '...', 'safety_steps' => '...',
]);
Sahmati::breaches()->extend($breach, now()->addDays(7));
Sahmati::breaches()->reportDraft($breach);
Sahmati::breaches()->markReported($breach, ['cause' => '...', 'remediation' => '...']);
```
```ts [Node]
const breach = await sahmati.breaches.record({ kind: 'confidentiality', description: 'Backup bucket was public' });
await sahmati.breaches.markInitialNotice(breach.id);
await sahmati.breaches.notify(breach.id, user, 'email', { description, consequences, mitigation, safety_steps });
await sahmati.breaches.extend(breach.id, newDeadline);
await sahmati.breaches.reportDraft(breach.id);
await sahmati.breaches.markReported(breach.id, { cause, remediation });
await sahmati.breaches.close(breach.id);
```
:::

- Every Rule 7(1) item is required in a person's notice. Sahmati records that you sent it; **you send it**.
- `reportDraft()` assembles the Rule 7(2)(b) items (i)–(vi), including the list of people told.
- The deadlines job emits `breach.report_due_soon` 24 hours before the deadline and `breach.report_overdue` after it.
- A breach goes `open` → `reported` → `closed`; other moves fail with `BREACH_STATE`.

The Laravel staff console has a breach register and a printable Board report.
