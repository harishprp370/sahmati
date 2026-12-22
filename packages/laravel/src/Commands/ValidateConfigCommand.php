<?php

namespace Sahmati\Laravel\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Sahmati\Laravel\Sahmati;
use Throwable;

class ValidateConfigCommand extends Command
{
    protected $signature = 'sahmati:validate';

    protected $description = 'Check config/sahmati.php against the Sahmati spec';

    public function handle(Sahmati $sahmati): int
    {
        $errors = [...$sahmati->validateConfig(), ...$this->schemaErrors()];

        if ($errors === []) {
            $this->components->info('Sahmati config is valid (spec '.$sahmati->specVersion().').');

            return self::SUCCESS;
        }

        $this->components->error(count($errors).' problem(s) in config/sahmati.php:');
        foreach ($errors as $error) {
            $this->line("  - {$error}");
        }

        return self::FAILURE;
    }

    /**
     * The update migrations are published, not loaded: after `composer update` without
     * `vendor:publish --tag=sahmati-migrations` and `migrate`, new code meets an old schema.
     *
     * @return list<string>
     */
    private function schemaErrors(): array
    {
        $t = fn (string $name) => config('sahmati.table_prefix', 'sahmati_').$name;
        try {
            if (! Schema::hasTable($t('consents'))) {
                return ['Sahmati tables are missing: run `php artisan sahmati:install` and `php artisan migrate`.'];
            }
            $missing = [];
            foreach (['principal_states' => 'erasure_generation', 'consents' => 'seq', 'processor_notifications' => 'claimed_until'] as $table => $column) {
                if (! Schema::hasColumn($t($table), $column)) {
                    $missing[] = "{$t($table)}.{$column}";
                }
            }
        } catch (Throwable $e) {
            return ['Could not read the database schema: '.$e->getMessage()];
        }

        return $missing === [] ? [] : ['The database is behind this version of sahmati/laravel (missing '.implode(', ', $missing).'): '
            .'run `php artisan vendor:publish --tag=sahmati-migrations` and `php artisan migrate`.'];
    }
}
