<?php

namespace Sahmati\Laravel\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Sahmati\Laravel\SahmatiServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [SahmatiServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('s', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        // Use the shared conformance config from the spec as the base.
        $app['config']->set('sahmati', array_replace_recursive(
            require __DIR__.'/../config/sahmati.php',
            self::specBaseConfig(),
        ));
    }

    protected function defineDatabaseMigrations(): void
    {
        $migration = require __DIR__.'/../database/migrations/create_sahmati_tables.php.stub';
        $migration->up();
        (require __DIR__.'/../database/migrations/update_sahmati_tables_0_2.php.stub')->up();
    }

    public static function specBaseConfig(): array
    {
        return json_decode(
            file_get_contents(__DIR__.'/../../../spec/conformance/base.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }
}
