<?php

namespace Sahmati\Laravel\Commands;

use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'sahmati:install {--force : Overwrite published migrations (config is never overwritten)}';

    protected $description = 'Publish the Sahmati config and migrations';

    public function handle(): int
    {
        $this->components->info('Installing Sahmati (DPDP building blocks).');

        // Never overwrite the app's config: it holds its purposes, notices and processors.
        // --force refreshes the migrations only.
        $this->callSilently('vendor:publish', ['--tag' => 'sahmati-config']);
        $this->components->task('Published config/sahmati.php (kept as it is if it exists)');

        $this->callSilently('vendor:publish', ['--tag' => 'sahmati-migrations', '--force' => $this->option('force')]);
        $this->components->task('Published migrations');

        $this->newLine();
        $this->line('Next steps:');
        $this->line('  1. Set SAHMATI_CONTACT, SAHMATI_WITHDRAW_URL and SAHMATI_RIGHTS_URL in .env');
        $this->line('  2. Declare your purposes in config/sahmati.php');
        $this->line('  3. Run: php artisan migrate');
        $this->line('  4. Check your setup: php artisan sahmati:validate');
        $this->newLine();
        $this->components->warn('Sahmati helps you build DPDP features. It is not legal advice.');

        return self::SUCCESS;
    }
}
