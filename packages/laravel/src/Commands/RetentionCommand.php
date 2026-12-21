<?php

namespace Sahmati\Laravel\Commands;

use Illuminate\Console\Command;
use Sahmati\Laravel\Retention\RetentionManager;

/**
 * Schedule daily: $schedule->command('sahmati:retention')->daily();
 */
class RetentionCommand extends Command
{
    protected $signature = 'sahmati:retention';

    protected $description = 'Erase data whose holds ended, flag purpose retention, run the inactivity rule';

    public function handle(RetentionManager $retention): int
    {
        $result = $retention->run();
        $this->components->twoColumnDetail('Erased after holds ended', (string) $result['erased']);
        $this->components->twoColumnDetail('Purpose retention due', (string) $result['retention_due']);
        $this->components->twoColumnDetail('Inactivity notices sent', (string) $result['inactivity_notices']);
        $this->components->twoColumnDetail('Erased for inactivity', (string) $result['inactivity_erased']);

        return self::SUCCESS;
    }
}
