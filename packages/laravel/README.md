# sahmati/laravel

DPDP Act building blocks for Laravel. Consent, notices, rights requests, logs, retention and breach records run **inside your app** and are stored in your own database.

> **Status: 0.x, early.** The API may change before 1.0. Most DPDP Rules apply from **13 May 2027**.
> Sahmati helps you build DPDP features. **It is not legal advice.**

- [Install](#install)
- [Purposes and notices](#purposes-and-notices)
- [Consent](#consent)
- [Children](#children)
- [Personal data](#personal-data)
- [Rights requests](#rights-requests)
- [Logs and holds](#logs-and-holds)
- [Retention](#retention)
- [Breaches](#breaches)
- [Re-notice for existing users](#re-notice-for-existing-users)
- [Events](#events)
- [Scheduling](#scheduling)
- [What Sahmati does not do](#what-sahmati-does-not-do)

A working app using all of this is in [`examples/laravel-demo`](../../examples/laravel-demo).

## Install

Requires PHP 8.2+ and Laravel 11, 12 or 13.

```bash
composer require sahmati/laravel
php artisan sahmati:install      # publishes config/sahmati.php and the migration
php artisan migrate
php artisan sahmati:validate     # checks your config against the spec
```

Set these in `.env`. They appear in every notice and response (Rule 3, Rule 9):

```dotenv
SAHMATI_CONTACT="Privacy Desk, privacy@example.com, +91 ..."
SAHMATI_WITHDRAW_URL="https://example.com/privacy"
SAHMATI_RIGHTS_URL="https://example.com/privacy"
```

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

- The ledger is **append-only**. Records are never updated or deleted.
- Granting needs a published notice (`NO_PUBLISHED_NOTICE`). Legitimate-use purposes can't take consent (`NOT_CONSENT_BASED`).
- **Fails closed**: if the consent store can't be read, `hasConsent()` returns false. Set `consent.fail_open` only if you're sure.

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
```

## Rights requests

Access, correction, erasure, grievance and nomination (ss.11–14). Each request gets a due date (90 days by default, Rule 14) and a response that always includes your contact details.

```php
$req = Sahmati::requests()->open($user, 'access', identityMethod: 'session');
Sahmati::requests()->complete($req);
$req->response;    // all personal data, consents, and who it was shared with (s.11(1)(b))

$req = Sahmati::requests()->open($user, 'erasure', identityMethod: 'otp');
Sahmati::requests()->complete($req);   // erases what isn't held, lists what is kept and why

Sahmati::requests()->reject($req, 'frivolous', 'Reason shown to the person');   // a reason is required
```

Erasure **restricts** the person straight away. Anything under a hold is kept, and the retention job erases it once the hold ends.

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

## Scheduling

```php
// routes/console.php
Schedule::command('sahmati:deadlines')->hourly();
Schedule::command('sahmati:retention')->daily();
```

## What Sahmati does not do

- **Send anything.** You send emails, SMS and Board reports. Sahmati records them and reminds you.
- **Verify identity.** Your app checks who someone is. Sahmati records how.
- **Decide your legal position.** Purposes, legitimate uses, retention periods and exemptions are your call.
- **Act as a Consent Manager** under Rule 4. It's a library, not a registered platform.

## How it's tested

Behaviour is defined in the language-neutral [spec](../../spec), and the package must pass the shared [conformance cases](../../spec/conformance) as well as its own tests.

```bash
composer install
composer test
```

## License
Apache-2.0
