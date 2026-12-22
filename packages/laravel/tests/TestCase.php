<?php

namespace Sahmati\Laravel\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        // SQLite in memory by default. CI also runs on MySQL and Postgres:
        // DB_CONNECTION=mysql|pgsql with DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD.
        $driver = getenv('DB_CONNECTION') ?: 'sqlite';
        $app['config']->set('database.connections.testing', $driver === 'sqlite'
            ? ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']
            : array_merge($app['config']->get("database.connections.{$driver}"), [
                'host' => getenv('DB_HOST') ?: '127.0.0.1',
                'port' => getenv('DB_PORT') ?: (in_array($driver, ['mysql', 'mariadb'], true) ? 3306 : 5432),
                'database' => getenv('DB_DATABASE') ?: 'sahmati',
                'username' => getenv('DB_USERNAME') ?: 'root',
                'password' => getenv('DB_PASSWORD') ?: '',
            ]));
        // DB_PREFIX: run everything on a connection with a table prefix (CI does this once).
        $app['config']->set('database.connections.testing.prefix', getenv('DB_PREFIX') ?: '');

        // Use the shared conformance config from the spec as the base.
        $app['config']->set('sahmati', array_replace_recursive(
            require __DIR__.'/../config/sahmati.php',
            self::specBaseConfig(),
        ));
    }

    protected function defineDatabaseMigrations(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            Schema::dropAllTables();   // a real server keeps tables between tests
        }
        $migration = require __DIR__.'/../database/migrations/create_sahmati_tables.php.stub';
        $migration->up();
        (require __DIR__.'/../database/migrations/update_sahmati_tables_0_2.php.stub')->up();
        (require __DIR__.'/../database/migrations/update_sahmati_tables_0_3.php.stub')->up();
        (require __DIR__.'/../database/migrations/update_sahmati_tables_0_4.php.stub')->up();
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
