<?php

namespace Sahmati\Laravel;

use Illuminate\Routing\Router;
use Sahmati\Laravel\Commands\InstallCommand;
use Sahmati\Laravel\Commands\SyncPurposesCommand;
use Sahmati\Laravel\Commands\ValidateConfigCommand;
use Sahmati\Laravel\Consent\ConsentLedger;
use Sahmati\Laravel\Http\Middleware\RequireConsent;
use Sahmati\Laravel\Notices\NoticeManager;
use Sahmati\Laravel\Principals\PrincipalManager;
use Sahmati\Laravel\Purposes\PurposeRegistry;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class SahmatiServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('sahmati')
            ->hasConfigFile()
            ->hasViews('sahmati')
            ->hasMigrations([
                'create_sahmati_tables',
                'update_sahmati_tables_0_2',
            ])
            ->hasCommands([
                InstallCommand::class,
                ValidateConfigCommand::class,
                SyncPurposesCommand::class,
                \Sahmati\Laravel\Commands\DeadlinesCommand::class,
                \Sahmati\Laravel\Commands\RetentionCommand::class,
                \Sahmati\Laravel\Commands\ProcessorsCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(Sahmati::class, fn ($app) => new Sahmati($app['config'], $app));
        $this->app->alias(Sahmati::class, 'sahmati');

        $this->app->singleton(PurposeRegistry::class);
        $this->app->singleton(NoticeManager::class);
        $this->app->singleton(PrincipalManager::class);
        $this->app->singleton(ConsentLedger::class);
        $this->app->scoped(\Sahmati\Laravel\Consent\ConsentMemo::class);
        $this->app->scoped(\Sahmati\Laravel\Notices\NoticeMemo::class);
        $this->app->singleton(\Sahmati\Laravel\Holds\HoldManager::class);
        $this->app->singleton(\Sahmati\Laravel\Logs\ProcessingLogger::class);
        $this->app->singleton(\Sahmati\Laravel\PersonalData\PersonalDataRegistry::class);
        $this->app->singleton(\Sahmati\Laravel\Requests\RequestManager::class);
        $this->app->singleton(\Sahmati\Laravel\Breaches\BreachManager::class);
        $this->app->singleton(\Sahmati\Laravel\Retention\RetentionManager::class);
        $this->app->singleton(\Sahmati\Laravel\Processors\ProcessorNotifier::class);
    }

    public function packageBooted(): void
    {
        $this->app->make(Router::class)->aliasMiddleware('sahmati.consent', RequireConsent::class);

        // Tell processors on withdrawal and erasure (only those with a 'notify' setting).
        $events = $this->app->make(\Illuminate\Contracts\Events\Dispatcher::class);
        $events->listen(\Sahmati\Laravel\Events\ConsentWithdrawn::class, [\Sahmati\Laravel\Processors\ProcessorNotifier::class, 'handleWithdrawn']);
        $events->listen(\Sahmati\Laravel\Events\PrincipalErased::class, [\Sahmati\Laravel\Processors\ProcessorNotifier::class, 'handleErased']);

        // <x-sahmati::consent-form />, <x-sahmati::banner />
        \Illuminate\Support\Facades\Blade::anonymousComponentPath(__DIR__.'/../resources/views/components', 'sahmati');

        // Ready-made screens and API, opt-in from the app's routes file.
        \Illuminate\Support\Facades\Route::macro('sahmati', function () {
            require __DIR__.'/../routes/sahmati.php';
        });
        \Illuminate\Support\Facades\Route::macro('sahmatiApi', function () {
            require __DIR__.'/../routes/sahmati-api.php';
        });

        // Staff console: denied until the app defines this Gate.
        $gate = $this->app->make(\Illuminate\Contracts\Auth\Access\Gate::class);
        $ability = config('sahmati.ui.admin_gate', 'sahmati.admin');
        if (! $gate->has($ability)) {
            $gate->define($ability, fn ($user = null) => false);
        }
    }
}
