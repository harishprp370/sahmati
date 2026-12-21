<?php

namespace Sahmati\Laravel\Commands;

use Illuminate\Console\Command;
use Sahmati\Laravel\Purposes\PurposeRegistry;
use Sahmati\Laravel\Sahmati;

class SyncPurposesCommand extends Command
{
    protected $signature = 'sahmati:sync';

    protected $description = 'Validate config and sync purposes to the database';

    public function handle(Sahmati $sahmati, PurposeRegistry $purposes): int
    {
        if ($errors = $sahmati->validateConfig()) {
            $this->components->error('Fix config/sahmati.php first (run sahmati:validate for details).');

            return self::FAILURE;
        }

        $count = $purposes->sync();
        $this->components->info("Synced {$count} purpose(s).");

        return self::SUCCESS;
    }
}
