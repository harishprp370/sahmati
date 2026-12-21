# sahmati/laravel

DPDP Act building blocks for Laravel, running **inside your app**: consent, notices, rights requests, retention and breach records stored in your own database.

> Status: early skeleton (spec v0.1). Not ready for production.
> Sahmati helps you build DPDP features. **It is not legal advice.**

## Requirements
PHP 8.2+, Laravel 11 or 12.

## Install
```bash
composer require sahmati/laravel
php artisan sahmati:install
php artisan migrate
php artisan sahmati:validate
```

## Usage (so far)
```php
// config/sahmati.php: declare purposes, then
Sahmati::notices()->publish(['marketing']);          // versioned notice (Rule 3)

class User extends Authenticatable { use \Sahmati\Laravel\Concerns\HasConsents; }

$user->consent('marketing')->grant();                 // linked to the current notice
$user->hasConsent('marketing');                       // true
$user->consent('marketing')->withdraw();              // fires ConsentWithdrawn (with processors)

Route::post('/newsletter', ...)->middleware('sahmati.consent:marketing');

// children (s.9)
Sahmati::principals()->markChild($child);
$g = Sahmati::principals()->addGuardian($child, $parent, 'parent', 'digilocker', verified: true);
$child->consent('marketing')->grant(options: ['actor' => 'guardian', 'actor_ref' => $g->id]);
```

## What's here so far
- Config with every setting from the spec; `sahmati:install`, `sahmati:validate`, `sahmati:sync`
- Migrations for every table in `spec/data-model.md`
- Purposes, versioned immutable notices, append-only consent ledger, route middleware
- Children: guardian consent, child-blocked purposes
- Events: `consent.granted`, `consent.denied`, `consent.withdrawn`, `notice.published`
- Fails closed when the consent store can't be read (configurable)

- Personal data: `HasPersonalData` trait (encrypt, mask, export, anonymise or delete), registry of where a person's data lives
- Rights requests: access (full export incl. consents and sharing), correction/update/completion, erasure, grievance, nomination; due dates; reject with reason; contact in every response; `sahmati:deadlines`
- Processing and sharing logs; holds (automatic 1-year Rule 8(3) hold, legal holds) that protect data from erasure

```php
class Customer extends Model {
    use HasPersonalData;
    protected array $personalData = ['name', 'email', 'pan' => 'encrypt|mask'];
}
Sahmati::personalData()->model(Customer::class)->model(Order::class, 'customer_id');

Sahmati::log($customer, 'create', 'account', $order->personalDataResource());
$req = Sahmati::requests()->open($customer, 'erasure', identityMethod: 'session');
Sahmati::requests()->complete($req);   // anonymises what isn't held; lists holds
```

- Breach register: 72h report deadline (with extensions), due-soon/overdue events, per-person notices checked against Rule 7(1), Board report draft with items (i)–(vi)
- Retention job: erases data when holds end, `retention.due` after a withdrawal, optional Third Schedule inactivity rule with a 48h warning
- Re-notice campaigns for people who consented before the law (s.5(2))

```php
// app/Console/Kernel.php or routes/console.php
Schedule::command('sahmati:deadlines')->hourly();
Schedule::command('sahmati:retention')->daily();

$breach = Sahmati::breaches()->record(['kind' => 'confidentiality', 'description' => '...']);
Sahmati::breaches()->notify($breach, $user, 'email', [...Rule 7(1) items]);
Sahmati::breaches()->reportDraft($breach);

Sahmati::notices()->deliver($notice, User::cursor(), 'email', fn ($ref, $notice) => /* send */);
```

Coming next (M5): demo app and docs, then a 0.x release.

## Development
```bash
composer install
composer test
```
Tests run on in-memory SQLite and use the shared config in `spec/conformance/base.json`.

## License
Apache-2.0
