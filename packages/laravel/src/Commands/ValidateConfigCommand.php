<?php

namespace Sahmati\Laravel\Commands;

use Illuminate\Console\Command;
use Sahmati\Laravel\Sahmati;

class ValidateConfigCommand extends Command
{
    protected $signature = 'sahmati:validate';

    protected $description = 'Check config/sahmati.php against the Sahmati spec';

    public function handle(Sahmati $sahmati): int
    {
        $errors = $sahmati->validateConfig();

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
}
