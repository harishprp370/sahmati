<?php

namespace Sahmati\Laravel\Events;

use Sahmati\Laravel\Models\DataRequest;
use Sahmati\Laravel\Support\PrincipalRef;

class RequestOverdue extends SahmatiEvent
{
    public const NAME = 'request.overdue';

    public function __construct(PrincipalRef $principal, public readonly DataRequest $request)
    {
        parent::__construct($principal);
    }

    protected function payload(): array
    {
        return ['request_id' => $this->request->id, 'due_at' => $this->request->due_at?->toIso8601ZuluString()];
    }
}
