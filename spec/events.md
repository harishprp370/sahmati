# Events

In-process events (Laravel events, Node EventEmitter). Names are canonical; ports MAY map them to class names (e.g. `consent.withdrawn` → `ConsentWithdrawn`).

Events are emitted after the change is saved and are best-effort: a listener that fails, or a process that stops before listeners finish, is not retried. Processor duties (s.6(6), s.8(7)(b)) that must not be lost go through ProcessorNotifications instead (PN-1 … PN-4), which are saved with the change and retried.

Every payload has `event`, `at` and, where relevant, `principal: {type, id}` and `tenant_id`.

| Event | When | Extra payload |
|---|---|---|
| `consent.granted` | C-1 grant | purpose, notice_id, actor |
| `consent.denied` | C-1 deny | purpose, notice_id |
| `consent.withdrawn` | C-9 | purpose, processors[] |
| `notice.published` | N-1 | notice_id, version, purpose_keys |
| `notice.delivered` | RN-1 | notice_id, channel |
| `request.opened` | new request | request_id, type, due_at |
| `request.completed` | R-3 / done | request_id, type, holds[] |
| `request.rejected` | R-6 | request_id, reason |
| `request.overdue` | R-7 | request_id, due_at |
| `principal.restricted` | R-2 | request_id |
| `principal.erased` | R-3 / H-3 | anonymised items, processors[] |
| `principal.inactivity_notice` | H-5 | erase_at |
| `breach.recorded` | B-2 | breach_id, report_due_at |
| `breach.report_due_soon` | B-2 | breach_id, report_due_at |
| `breach.report_overdue` | B-2 | breach_id |
| `data.shared` | L-1 | recipient_id, data_items |
| `retention.due` | H-4 | purpose (fired once per withdrawal) |
| `processor.notification_failed` | PN-3 | processor, source_event, attempts, error |
