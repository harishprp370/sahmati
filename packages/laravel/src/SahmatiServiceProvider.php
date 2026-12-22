<?php

namespace Sahmati\Laravel;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Sahmati\Laravel\Breaches\BreachManager;
use Sahmati\Laravel\Commands\DeadlinesCommand;
use Sahmati\Laravel\Commands\InstallCommand;
use Sahmati\Laravel\Commands\ProcessorsCommand;
use Sahmati\Laravel\Commands\RetentionCommand;
use Sahmati\Laravel\Commands\SyncPurposesCommand;
use Sahmati\Laravel\Commands\ValidateConfigCommand;
use Sahmati\Laravel\Consent\ConsentLedger;
use Sahmati\Laravel\Consent\ConsentMemo;
use Sahmati\Laravel\Events\ConsentWithdrawn;
use Sahmati\Laravel\Events\PrincipalErased;
use Sahmati\Laravel\Holds\HoldManager;
use Sahmati\Laravel\Http\Middleware\RequireConsent;
use Sahmati\Laravel\Logs\ProcessingLogger;
use Sahmati\Laravel\Notices\NoticeManager;
use Sahmati\Laravel\Notices\NoticeMemo;
use Sahmati\Laravel\PersonalData\PersonalDataRegistry;
use Sahmati\Laravel\Principals\PrincipalManager;
use Sahmati\Laravel\Processors\ProcessorNotifier;
use Sahmati\Laravel\Purposes\PurposeRegistry;
use Sahmati\Laravel\Requests\RequestManager;
use Sahmati\Laravel\Retention\RetentionManager;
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
                DeadlinesCommand::class,
                RetentionCommand::class,
                ProcessorsCommand::class,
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
        $this->app->scoped(ConsentMemo::class);
        $this->app->scoped(NoticeMemo::class);
        $this->app->singleton(HoldManager::class);
        $this->app->singleton(ProcessingLogger::class);
        $this->app->singleton(PersonalDataRegistry::class);
        $this->app->singleton(RequestManager::class);
        $this->app->singleton(BreachManager::class);
        $this->app->singleton(RetentionManager::class);
        $this->app->singleton(ProcessorNotifier::class);
    }

    public function packageBooted(): void
    {
        $this->app->make(Router::class)->aliasMiddleware('sahmati.consent', RequireConsent::class);

        // Tell processors on withdrawal and erasure (only those with a 'notify' setting).
        $events = $this->app->make(Dispatcher::class);
        $events->listen(ConsentWithdrawn::class, [ProcessorNotifier::class, 'handleWithdrawn']);
        $events->listen(PrincipalErased::class, [ProcessorNotifier::class, 'handleErased']);

        // <x-sahmati::consent-form />, <x-sahmati::banner />
        Blade::anonymousComponentPath(__DIR__.'/../resources/views/components', 'sahmati');

        // Ready-made screens and API, opt-in from the app's routes file.
        Route::macro('sahmati', function () {
            require __DIR__.'/../routes/sahmati.php';
        });
        Route::macro('sahmatiApi', function () {
            require __DIR__.'/../routes/sahmati-api.php';
        });

        // Staff console: denied until the app defines this Gate.
        $gate = $this->app->make(Gate::class);
        $ability = config('sahmati.ui.admin_gate', 'sahmati.admin');
        if (! $gate->has($ability)) {
            $gate->define($ability, fn ($user = null) => false);
        }
    }
}
