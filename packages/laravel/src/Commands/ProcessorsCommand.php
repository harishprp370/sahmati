<?php

namespace Sahmati\Laravel\Commands;

use Illuminate\Console\Command;
use Sahmati\Laravel\Models\ProcessorNotification;
use Sahmati\Laravel\Processors\ProcessorNotifier;

class ProcessorsCommand extends Command
{
    protected $signature = 'sahmati:processors {--retry : Send failed notifications again} {--stuck : Send notifications saved but never queued (run from the scheduler)}';

    protected $description = 'Show processor notification status, or retry failed ones';

    public function handle(ProcessorNotifier $notifier): int
    {
        if ($this->option('stuck')) {
            $this->components->info($notifier->sendStuck().' notification(s) queued.');

            return self::SUCCESS;
        }
        if ($this->option('retry')) {
            $this->components->info($notifier->retryFailed().' notification(s) queued again.');

            return self::SUCCESS;
        }

        $rows = ProcessorNotification::query()
            ->selectRaw('processor, status, count(*) as total')
            ->groupBy('processor', 'status')->orderBy('processor')->get();

        $this->table(['Processor', 'Status', 'Count'], $rows->map->only(['processor', 'status', 'total'])->all());

        return self::SUCCESS;
    }
}
