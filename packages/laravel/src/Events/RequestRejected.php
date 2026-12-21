<?php

namespace Sahmati\Laravel\Events;

use Sahmati\Laravel\Models\DataRequest;
use Sahmati\Laravel\Support\PrincipalRef;

class RequestRejected extends SahmatiEvent
{
    public const NAME = 'request.rejected';

    public function __construct(PrincipalRef $principal, public readonly DataRequest $request)
    {
        parent::__construct($principal);
    }

    protected function payload(): array
    {
        return ['request_id' => $this->request->id, 'reason' => $this->request->rejected_reason];
    }
}
