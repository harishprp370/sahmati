<?php

namespace Sahmati\Laravel\Events;

use Sahmati\Laravel\Models\Breach;

class BreachReportOverdue extends SahmatiEvent
{
    public const NAME = 'breach.report_overdue';

    public function __construct(public readonly Breach $breach)
    {
        parent::__construct();
    }

    protected function payload(): array
    {
        return ['breach_id' => $this->breach->id];
    }
}
