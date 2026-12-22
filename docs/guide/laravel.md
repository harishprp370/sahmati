# Laravel

`sahmati/laravel` works with Laravel 11, 12 and 13 on PHP 8.2 or later. It brings ready-made screens (a privacy centre, cookie banner and staff console) as well as the APIs.

## Install

```bash
composer require sahmati/laravel
php artisan sahmati:install      # publishes config/sahmati.php and the migrations
php artisan migrate
```

Keep `app.timezone` as `UTC` (the Laravel default): deadlines are stored in UTC.

Set your contact and links in `.env`. They appear in every notice and every answer to a request (Rule 3, Rule 9):

```dotenv
SAHMATI_CONTACT="Privacy Desk, privacy@example.com, +91 ..."
SAHMATI_WITHDRAW_URL="https://example.com/privacy"
SAHMATI_RIGHTS_URL="https://example.com/privacy"
```

## Declare your purposes

In `config/sahmati.php`:

```php
'purposes' => [
    'account' => [
        'name' => 'Your account',
        'basis' => 'legitimate_use',
        'legitimate_use' => 'voluntary',
        'data_items' => ['name', 'email'],
        'description' => 'Create and run your account.',
    ],
    'marketing' => [
        'name' => 'Newsletter',
        'basis' => 'consent',
        'data_items' => ['email'],
        'description' => 'Send you our newsletter.',
        'retention_days' => 30,
    ],
],
```

Check it, sync it and publish the first notice:

```bash
php artisan sahmati:validate
php artisan sahmati:sync
php artisan tinker --execute="Sahmati::notices()->publish(['account', 'marketing'])"
```

## Add the screens

```php
// routes/web.php
Route::sahmati();      // /privacy, /privacy/notice, banner endpoint, /privacy-admin
```

```php
// AppServiceProvider::boot(): staff access is denied until you define this
Gate::define('sahmati.admin', fn (User $user) => $user->is_admin);
```

## Record consent at sign-up

```blade
{{-- the notice, plus unticked choices --}}
<x-sahmati::consent-form :purposes="['marketing']" />
```

```php
Sahmati::ui()->recordChoices($user, ['marketing'], $request->input('sahmati_consents', []), $request);
```

## Check it before you use the data

```php
use Sahmati\Laravel\Concerns\HasConsents;

class User extends Authenticatable { use HasConsents; }

if ($user->hasConsent('marketing')) { /* send */ }

Route::post('/newsletter', ...)->middleware('sahmati.consent:marketing');   // 403 without consent
```

## Tell Sahmati where personal data lives

```php
use Sahmati\Laravel\Concerns\HasPersonalData;

class User extends Authenticatable
{
    use HasConsents, HasPersonalData;
    protected array $personalData = ['name', 'email', 'phone' => 'encrypt|mask'];
}

// in a service provider
Sahmati::personalData()->model(User::class)->model(Order::class, 'user_id');
```

Now access requests export this data and erasure anonymises it.

## Schedule the jobs

```php
// routes/console.php
Schedule::command('sahmati:deadlines')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('sahmati:retention')->daily()->withoutOverlapping()->onOneServer();
```

## Next steps

- Turn on the [cookie banner](/features/ui) for analytics and ads.
- Add [holds](/features/retention) for data other laws make you keep.
- Configure [processors](/features/processors) so they're told about withdrawals and erasures.
- Read the full [package README](https://github.com/harishprp370/sahmati/tree/main/packages/laravel), or run the [Laravel demo](https://github.com/harishprp370/sahmati/tree/main/examples/laravel-demo).
