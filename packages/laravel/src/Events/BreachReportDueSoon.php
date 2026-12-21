<?php

namespace Sahmati\Laravel\Events;

use Sahmati\Laravel\Models\Breach;

class BreachReportDueSoon extends SahmatiEvent
{
    public const NAME = 'breach.report_due_soon';

    public function __construct(public readonly Breach $breach)
    {
        parent::__construct();
    }

    protected function payload(): array
    {
        return ['breach_id' => $this->breach->id, 'report_due_at' => $this->breach->report_due_at?->toIso8601ZuluString()];
    }
}
