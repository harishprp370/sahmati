<?php

namespace Sahmati\Laravel\Events;

use Sahmati\Laravel\Models\DataRequest;
use Sahmati\Laravel\Support\PrincipalRef;

class RequestCompleted extends SahmatiEvent
{
    public const NAME = 'request.completed';

    public function __construct(PrincipalRef $principal, public readonly DataRequest $request, public readonly array $holds = [])
    {
        parent::__construct($principal);
    }

    protected function payload(): array
    {
        return ['request_id' => $this->request->id, 'type' => $this->request->type, 'holds' => $this->holds];
    }
}
