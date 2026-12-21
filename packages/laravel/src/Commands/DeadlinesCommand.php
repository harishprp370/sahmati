<?php

namespace Sahmati\Laravel\Commands;

use Illuminate\Console\Command;
use Sahmati\Laravel\Sahmati;

/**
 * Schedule hourly: $schedule->command('sahmati:deadlines')->hourly();
 */
class DeadlinesCommand extends Command
{
    protected $signature = 'sahmati:deadlines';

    protected $description = 'Fire events for overdue rights requests and breach reports due soon or overdue';

    public function handle(Sahmati $sahmati): int
    {
        $count = $sahmati->checkDeadlines();
        $this->components->info("{$count} deadline event(s) fired.");

        return self::SUCCESS;
    }
}
