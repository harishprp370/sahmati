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
            ->hasMigrations([
                'create_sahmati_tables',
            ])
            ->hasCommands([
                InstallCommand::class,
                ValidateConfigCommand::class,
                SyncPurposesCommand::class,
                \Sahmati\Laravel\Commands\DeadlinesCommand::class,
                \Sahmati\Laravel\Commands\RetentionCommand::class,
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
        $this->app->singleton(\Sahmati\Laravel\Holds\HoldManager::class);
        $this->app->singleton(\Sahmati\Laravel\Logs\ProcessingLogger::class);
        $this->app->singleton(\Sahmati\Laravel\PersonalData\PersonalDataRegistry::class);
        $this->app->singleton(\Sahmati\Laravel\Requests\RequestManager::class);
        $this->app->singleton(\Sahmati\Laravel\Breaches\BreachManager::class);
        $this->app->singleton(\Sahmati\Laravel\Retention\RetentionManager::class);
    }

    public function packageBooted(): void
    {
        $this->app->make(Router::class)->aliasMiddleware('sahmati.consent', RequireConsent::class);
    }
}
