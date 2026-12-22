# sahmati/laravel

> This is the Laravel package of [Sahmati](https://github.com/harishprp370/sahmati). Its code, issues and pull requests live in that repository; `harishprp370/sahmati-laravel` is a read-only copy published for Packagist.

DPDP Act building blocks for Laravel. Consent, notices, rights requests, logs, retention and breach records run **inside your app** and are stored in your own database.

> **Status: 0.x, early.** The API may change before 1.0. Most DPDP Rules apply from **13 May 2027**.
> Sahmati helps you build DPDP features. **It is not legal advice.**

- [Install](#install)
- [Ready-made screens](#ready-made-screens)
- [Purposes and notices](#purposes-and-notices)
- [Consent](#consent)
- [Children](#children)
- [Personal data](#personal-data)
- [Rights requests](#rights-requests)
- [Logs and holds](#logs-and-holds)
- [Retention](#retention)
- [Breaches](#breaches)
- [Re-notice for existing users](#re-notice-for-existing-users)
- [Connectors: cloud storage, other systems, processors](#connectors)
- [Events](#events)
- [Scheduling](#scheduling)
- [What Sahmati does not do](#what-sahmati-does-not-do)

A working app using all of this is in [`examples/laravel-demo`](../../examples/laravel-demo).

## Install

Requires PHP 8.2+ and Laravel 11.22+, 12 or 13. Laravel 11 no longer receives security fixes, and recent Composer versions refuse to install or update it unless you set `composer config audit.block-insecure false`, so move to 12 or 13 when you can. Tested on SQLite, MySQL 8.4, MariaDB 11.4 and PostgreSQL 17; SQL Server is untested. Set `app.timezone` to `UTC` (the Laravel default): deadlines are stored as UTC.

```bash
composer require sahmati/laravel
php artisan sahmati:install      # publishes config/sahmati.php and the migrations
php artisan migrate
php artisan sahmati:validate     # checks your config, and that the database is up to date
```

**In production you need a queue worker and the scheduler** (see [Scheduling](#scheduling)). On the `sync` queue, webhooks and the whole erasure run inside the web request, and without the scheduler deadlines, retention and stuck webhooks are never handled.

**Principal ids** are compared the way your database compares strings: on MySQL, MariaDB and SQL Server that is case-insensitive by default, so ids that differ only by case count as one person. Use numeric ids, ULIDs or UUIDs, or a binary collation on the `principal_id` columns.

### Upgrading

Update migrations are published, not loaded from the package. After `composer update`:

```bash
php artisan vendor:publish --tag=sahmati-migrations   # adds the new update_sahmati_tables_* files only
php artisan migrate
php artisan sahmati:validate                          # says if the database is still behind
```

`sahmati:install --force` refreshes the migrations and never overwrites `config/sahmati.php`. Read the [changelog](CHANGELOG.md) for each release.

Set these in `.env`. They appear in every notice and response (Rule 3, Rule 9):

```dotenv
SAHMATI_CONTACT="Privacy Desk, privacy@example.com, +91 ..."
SAHMATI_WITHDRAW_URL="https://example.com/privacy"
SAHMATI_RIGHTS_URL="https://example.com/privacy"
```

## Ready-made screens

Add one line to `routes/web.php` and you get working privacy pages:

```php
Route::sahmati();      // privacy centre, public notice, banner endpoint, staff console
Route::sahmatiApi();   // optional JSON API for SPAs and mobile apps
```

| Page | URL | Who |
|---|---|---|
| Privacy centre: turn uses on or off, consent history, requests, download my data | `/privacy` | signed-in person |
| Current privacy notice | `/privacy/notice` | anyone |
| Staff console: requests by due date, complete or reject with a reason, holds, breach register, Board report, processor notifications | `/privacy-admin` | staff |

**Staff access** is denied until you define the Gate:

```php
// AppServiceProvider::boot()
Gate::define('sahmati.admin', fn (User $user) => $user->is_admin);
```

**Components** for your own pages:

```blade
{{-- In your sign-up form: the notice, plus unticked choices --}}
<x-sahmati::consent-form :purposes="['marketing', 'analytics']" />

{{-- In your layout: cookie/tracking banner for config('sahmati.ui.banner_purposes') --}}
<x-sahmati::banner />
```

```php
// Sign-up controller: ticked = granted, the rest = denied, with IP, user agent and the notice shown
Sahmati::ui()->recordChoices($user, ['marketing', 'analytics'], $request->input('sahmati_consents', []), $request);
```

The banner gives **Accept** and **Reject** equal weight and remembers visitors who aren't signed in, using an anonymous cookie id. The id is a random UUID, sent with `Secure` when `session.secure` is on or the request came over HTTPS. Routes are throttled per minute by `sahmati.ui.throttle` (`requests`, `consents`, `banner`, `reads`); behind a load balancer, configure Laravel's `TrustProxies` so guests are keyed by their real IP.

**Make it look like your app:**
- Set `sahmati.ui.layout` to your layout view (it needs `@yield('content')`), and the pages render inside it.
- Override colours with CSS variables: `.sahmati { --sahmati-accent: #4f46e5; --sahmati-radius: 4px; }`. Add the class `s-dark-auto` for automatic dark mode.
- Or publish the Blade views and edit them: `php artisan vendor:publish --tag=sahmati-views`.

Paths, middleware, which purposes and request types are shown, and whether access requests are answered instantly are all set in `config('sahmati.ui')`.

**JSON API** (`Route::sahmatiApi()`). The signed-in routes use `auth:sanctum` by default, so install [Sanctum](https://laravel.com/docs/sanctum) or set `ui.api_middleware` to your own (e.g. `['web', 'auth']`); without it those routes return 500.

| Method | Path | |
|---|---|---|
| GET | `/api/privacy` | consents, requests, contact |
| POST | `/api/privacy/consents/{purpose}` | `{"action": "grant" \| "withdraw" \| "deny"}` |
| GET | `/api/privacy/history` | consent records |
| POST | `/api/privacy/requests` | `{"type": "access", "message": "..."}` |
| GET | `/api/privacy/requests/{id}` | status and response (own requests only) |
| GET | `/api/privacy/notice/{purpose}` | current notice (public) |
| GET | `/api/privacy/banner` | banner purposes and choices (guests too, visitor cookie; `web` middleware) |
| POST | `/api/privacy/banner` | `{"choice": "accept" \| "reject" \| "custom", "purposes": [...]}` |

The full contract is in [spec/http.md](../../spec/http.md). Answers are sent with `Cache-Control: no-store`. [`@sahmati/widgets`](../widgets) provides ready-made web components and React components for this API.

Errors come back as `422 {"error": "CHILD_NEEDS_GUARDIAN", "message": "..."}`.

## Purposes and notices

Declare each reason you process personal data in `config/sahmati.php`:

```php
'purposes' => [
    'account' => [
        'name' => 'Your account',
        'basis' => 'legitimate_use',          // s.7: no consent needed
        'legitimate_use' => 'voluntary',
        'data_items' => ['name', 'email'],
        'description' => 'Create and run your account.',
    ],
    'marketing' => [
        'name' => 'Newsletter',
        'basis' => 'consent',
        'data_items' => ['email'],
        'description' => 'Send you our newsletter.',
        'retention_days' => 30,               // after withdrawal, see Retention
    ],
    'ads_tracking' => [
        'name' => 'Personalised ads',
        'basis' => 'consent',
        'data_items' => ['browsing history'],
        'description' => 'Show ads based on what you view.',
        'child_blocked' => true,              // s.9(3): never for children
    ],
],
```

Then sync them and publish a notice. A notice is **versioned and immutable**: publishing again creates a new version, and every consent points to the exact version the person saw.

```php
use Sahmati\Laravel\Facades\Sahmati;

Sahmati::purposes()->sync();                         // or: php artisan sahmati:sync
$notice = Sahmati::notices()->publish(['account', 'marketing', 'ads_tracking']);

Sahmati::notices()->current('marketing')->body;      // show this before asking for consent
```

Publishing fails with `NOTICE_INCOMPLETE` if a Rule 3 item is missing (data items, purpose, how to withdraw, how to use rights, how to complain to the Board).

## Consent

```php
use Sahmati\Laravel\Concerns\HasConsents;

class User extends Authenticatable
{
    use HasConsents;
}

$user->consent('marketing')->grant('web', ['ip' => $request->ip()]);
$user->consent('ads_tracking')->deny('web');
$user->hasConsent('marketing');                      // true
$user->consent('marketing')->withdraw();             // as easy as giving it (s.6(4))
$user->consentHistory();                             // append-only proof (s.6(10))
```

Protect a route:

```php
Route::get('/newsletter', ...)->middleware('sahmati.consent:marketing');   // 403 without consent
```

- The ledger is **append-only**: Sahmati never updates or deletes records, and the models refuse it. Your own code can still change rows with raw queries, so keep those out of the tables (see Known limitations).
- Granting needs a published notice (`NO_PUBLISHED_NOTICE`). Legitimate-use purposes can't take consent (`NOT_CONSENT_BASED`).
- **Fails closed**: if the consent store can't be read, `hasConsent()` returns false. To change this, set `consent.on_failure` to `cache` or `open`, and only if you're sure.

You don't need an Eloquent model. Anything can be a person:

```php
Sahmati::consent(['type' => 'guest', 'id' => $sessionId], 'marketing')->grant();
```

## Children

A person under 18 can't consent for themselves (s.9). Consent must come from a verified parent or guardian, and `child_blocked` purposes are refused completely.

```php
Sahmati::principals()->markChild($child);
$guardian = Sahmati::principals()->addGuardian($child, $parent, 'parent', 'digilocker', verified: true);

$child->consent('marketing')->grant(options: ['actor' => 'guardian', 'actor_ref' => $guardian->id]);
$child->consent('ads_tracking')->grant(...);         // CHILD_BLOCKED_PURPOSE
```

**You** verify the guardian (DigiLocker, an existing verified account, etc., Rule 10). Sahmati records how they were verified.

## Personal data

Mark the fields that hold personal data. Sahmati uses this list for exports and erasure.

```php
use Sahmati\Laravel\Concerns\HasPersonalData;

class User extends Authenticatable
{
    use HasPersonalData;

    protected array $personalData = ['name', 'email', 'phone' => 'encrypt|mask'];

    // For NOT NULL / unique columns, say what "erased" looks like:
    public function anonymisedValue(string $field): mixed
    {
        return $field === 'email' ? "erased-{$this->id}@invalid.example" : null;
    }
}

$user->masked('phone');                              // ••••••3210

// In a service provider: where each person's data lives
Sahmati::personalData()->model(User::class)->model(Order::class, 'user_id');
// If you have more than one kind of person (User, Admin), say who the foreign key points to:
Sahmati::personalData()->model(Admin::class)->model(AuditNote::class, 'admin_id', for: Admin::class);
```

Rows are only matched for the same kind of person, so `User 5` never touches `Admin 5`. Soft-deleted rows are included and really deleted. Access exports are stored encrypted, and erasure wipes earlier exports.

## Rights requests

Access, correction, erasure, grievance and nomination (ss.11–14). Each request gets a due date (30 days by default; Rule 14 allows at most 90) and a response that always includes your contact details.

```php
$req = Sahmati::requests()->open($user, 'access', identityMethod: 'session');
$req = Sahmati::requests()->complete($req);   // returns the updated request
$req->response;    // all personal data, consents, and who it was shared with (s.11(1)(b))

$req = Sahmati::requests()->open($user, 'erasure', identityMethod: 'otp');
Sahmati::requests()->complete($req);   // erases what isn't held, lists what is kept and why
                                       // (runs as the RunErasure job: on a real queue it finishes in the background)

Sahmati::requests()->reject($req, 'frivolous', 'Reason shown to the person');   // a reason is required
// start(), complete() and reject() take by: 'staff:42', saved as handled_by (the staff console fills it in).
// An erasure that has started erasing can't be rejected (ERASURE_STARTED): complete it.
```

Erasure **restricts** the person straight away. Rejecting it lifts the restriction; nothing is erased unless the request is completed. A purpose can keep running during a restriction if a hold names it: `Sahmati::holds()->add($user, 'legal', 'GST Act s.36', $until, ['purpose:billing'])`. Anything under a hold is kept, and the retention job erases it once the hold ends.

**Encryption keys:** request responses (access exports), erasure progress and processor notifications use Laravel's encrypted casts, so they are encrypted with `APP_KEY`. To rotate it, put the old key in `APP_PREVIOUS_KEYS` (comma-separated) and set the new `APP_KEY`: Laravel reads with either and writes with the new one. Stored values are not rewritten until they are saved again, so keep the old key there while old requests matter. If a key is lost anyway, the request list, admin screens and erasure keep working: an unreadable `response` or `progress` reads as `['unreadable' => true]` (plus `'export' => 'unreadable'` on access requests), and erasure overwrites old exports without reading them. Fields of your own models marked `encrypt` are ordinary Laravel encrypted casts and still need the key.

**Identity:** you check who is asking. Sahmati records the method you used.

## Logs and holds

```php
Sahmati::log($user, 'create', 'account', $user->personalDataResource());
Sahmati::logs()->share($user, 'mailer', ['email'], 'marketing');   // shows up in access requests

Sahmati::holds()->add($user, 'legal', 'Income Tax Act s.44AA', until: now()->addYears(8));
```

Every processing log puts a **one-year hold** on the related data (Rule 8(3)). Erasure skips held data and erases it once the hold ends.

## Retention

`sahmati:retention` (run daily) does three things:

1. **Erases data whose holds have ended** for people who asked for erasure, then marks them anonymised.
2. Fires **`retention.due`** once when a withdrawn purpose's `retention_days` have passed. Listen for it to delete data used only for that purpose.
3. Optional **inactivity rule** (Third Schedule: large e-commerce, gaming and social media). The person is warned (`principal.inactivity_notice`, at least 48h ahead) and erased if they don't come back. Call `Sahmati::principals()->touch($user)` on activity.

```php
'retention' => ['inactivity' => ['enabled' => true, 'class' => 'ecommerce', 'period_days' => 1095, 'notice_hours' => 48]],
```

## Breaches

```php
$breach = Sahmati::breaches()->record([
    'kind' => 'confidentiality',     // or integrity, availability
    'description' => 'Backup bucket was public',
    'aware_at' => $whenYouFoundOut,  // Board report due 72h after this
]);

Sahmati::breaches()->markInitialNotice($breach);           // told the Board without delay
Sahmati::breaches()->notify($breach, $user, 'email', [     // every Rule 7(1) item is required
    'description' => '...', 'consequences' => '...', 'mitigation' => '...', 'safety_steps' => '...',
]);
Sahmati::breaches()->extend($breach, now()->addDays(7));   // if the Board allows more time
Sahmati::breaches()->reportDraft($breach);                 // Rule 7(2)(b) items (i)–(vi)
Sahmati::breaches()->markReported($breach, ['cause' => '...', 'remediation' => '...']);
```

`sahmati:deadlines` fires `breach.report_due_soon` 24h before the deadline and `breach.report_overdue` after it.

## Re-notice for existing users

People who consented before the Act applied must get a notice "as soon as reasonably practicable" (s.5(2)):

```php
$notice = Sahmati::notices()->publish(['marketing']);
Sahmati::notices()->deliver($notice, User::cursor(), 'email', function ($ref, $notice) {
    // send it however you like
});
Sahmati::notices()->acknowledge($notice, $user);   // when they open or accept it
```

Each person gets it once, so running it again is safe.

## Connectors

Personal data often lives outside your database, and processors (mail, payments, analytics) hold copies. Connectors bring them into access and erasure requests.

### Files on cloud storage: AWS S3, Google Cloud Storage, Azure Blob, R2, MinIO

These use your Laravel filesystem disks, so any driver works. Configure the disk in `config/filesystems.php` (install the matching Flysystem adapter), then:

```php
Sahmati::personalData()->storage('uploads', disk: 's3', paths: [
    'avatars/{id}.jpg',      // one file
    'documents/{id}/',       // everything under this folder
]);
```

Access requests list the files (path, size, date), and erasure deletes them. To keep a file, put it under a hold: `['disk:s3/documents/5/invoice.pdf']`.

### Other systems over HTTP: CRM, support desk, analytics

```php
Sahmati::personalData()->http('crm',
    export: 'https://crm.example.com/api/people/{id}',   // GET, returns JSON
    erase: 'https://crm.example.com/api/people/{id}',    // DELETE, must return 2xx (404 = nothing there)
    headers: ['Authorization' => 'Bearer '.config('services.crm.token')],
);
```

Erasure runs source by source (your models, files, each HTTP API), outside any database transaction, as the queued `RunErasure` job. Each source's result is saved on the request (`$request->progress`, also shown on the admin screen). If a source fails, the request stays `in_progress`, the person stays restricted, and the job retries; pressing Complete again also retries, and only the failed sources run. The request is completed, and processors told, only when every source has succeeded.

Each item is erased once (spec H-6). Sahmati records what it erased in `sahmati_erasures`, so the daily retention job never repeats an erasure or sends the same `PrincipalErased` again. When a hold ends later, the event lists only the newly erased items.

### Telling processors automatically (s.6(6), s.8(7)(b))

When someone withdraws consent or is erased, every processor with a `notify` setting is told:

```php
'processors' => [
    'mailer' => [
        'name' => 'Mail Co', 'purposes' => ['marketing'], 'data_items' => ['email'],
        'notify' => ['webhook' => 'https://mailco.example/hooks/privacy', 'secret' => env('MAILCO_WEBHOOK_SECRET')],
    ],
    'payments' => [
        'name' => 'PayCo', 'purposes' => ['billing'], 'data_items' => ['name', 'email'],
        'notify' => ['class' => App\Privacy\TellPayCo::class],   // implements Sahmati\Laravel\Processors\Notifier, e.g. calls their SDK
    ],
],
```

```php
// Processors need to recognise the person. This runs BEFORE erasure, so the email still exists.
Sahmati::processors()->identifyUsing(fn (PrincipalRef $ref, string $processor) => [
    'email' => User::find($ref->id)?->email,
]);
```

- **Webhooks are signed.** The body is JSON. `X-Sahmati-Signature: sha256=HMAC_SHA256(secret, X-Sahmati-Timestamp + "." + body)`. The receiver should check the signature and reject old timestamps.
- **Queued with retries:** 1m, 5m, 15m, 1h, then 6h. Every attempt is logged, which is your proof the processor was told. With the `sync` queue a failure is logged but never breaks the person's request.
- **Saved with the change.** The notification rows are written in the same database transaction as the withdrawal or erasure, so a crash afterwards cannot lose them. Schedule `php artisan sahmati:processors --stuck` (every 15 minutes, say) to queue rows whose send job never reached the queue. Delivery is at least once: de-duplicate on `delivery_id`.
- **Identifiers are encrypted** while waiting, and removed once delivered.
- After the last retry, `ProcessorNotificationFailed` fires. You can follow up from **Staff → Processors**, or run `php artisan sahmati:processors --retry`.

Body example:

```json
{"event":"consent.withdrawn","delivery_id":"01J...","processor":"mailer","principal":{"type":"App\\Models\\User","id":"5"},
 "identifiers":{"email":"asha@example.com"},"data_items":["email"],"purpose":"marketing","instruction":"stop_processing","at":"2027-06-01T10:00:00Z"}
```

## Events

Each event is a Laravel event with a spec name in `::NAME` and a `toArray()` payload. Listen for them to send emails, call processors, and so on.

| Event | When |
|---|---|
| `ConsentGranted`, `ConsentDenied`, `ConsentWithdrawn` | Consent recorded. Withdrawn lists the processors to tell (s.6(6)) |
| `NoticePublished`, `NoticeDelivered` | Notice versions and re-notices |
| `RequestOpened`, `RequestCompleted`, `RequestRejected`, `RequestOverdue` | Rights requests |
| `PrincipalRestricted`, `PrincipalErased` | Erasure. Erased lists the processors to tell (s.8(7)(b)) |
| `DataShared` | Shared with a processor |
| `RetentionDue`, `InactivityNotice` | Retention job |
| `BreachRecorded`, `BreachReportDueSoon`, `BreachReportOverdue` | Breaches |
| `ProcessorNotificationFailed` | A processor could not be told after every retry |

## Scheduling

```php
// routes/console.php
Schedule::command('sahmati:deadlines')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('sahmati:retention')->daily()->withoutOverlapping()->onOneServer();
Schedule::command('sahmati:processors --stuck')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
```

All three are needed. Run a queue worker too (`php artisan queue:work`): erasures and processor webhooks are queued jobs.

## What Sahmati does not do

- **Send messages to people or the Board.** You send emails, SMS and Board reports; Sahmati records them and reminds you. (Processor webhooks are the one thing it sends, if you configure them.)
- **Verify identity.** Your app checks who someone is. Sahmati records how.
- **Decide your legal position.** Purposes, legitimate uses, retention periods and exemptions are your call.
- **Act as a Consent Manager** under Rule 4. It's a library, not a registered platform.

## Known limitations (0.x)

- **Multi-tenancy** isn't available yet. The setting was removed until every query is scoped.
- **Inactivity erasure** erases everything not held; per-purpose exemptions aren't applied yet.
- **Children** are only treated as children after `markChild()`. Sahmati doesn't read dates of birth.
- **Consent records** (with IP and user agent) are kept indefinitely; `consent.record_retention_years` isn't enforced yet.
- **Append-only** notices and consents are protected in Eloquent, not by database triggers.
- Schedule jobs with `->withoutOverlapping()->onOneServer()`.

## How it's tested

Behaviour is defined in the language-neutral [spec](../../spec), and the package must pass the shared [conformance cases](../../spec/conformance) as well as its own tests.

```bash
composer install
composer test
```

## License
Apache-2.0
