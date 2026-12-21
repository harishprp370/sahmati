<?php

namespace Sahmati\Laravel\Events;

use Sahmati\Laravel\Models\SharingLog;
use Sahmati\Laravel\Support\PrincipalRef;

class DataShared extends SahmatiEvent
{
    public const NAME = 'data.shared';

    public function __construct(PrincipalRef $principal, public readonly SharingLog $log)
    {
        parent::__construct($principal);
    }

    protected function payload(): array
    {
        return ['recipient_id' => $this->log->recipient_id, 'data_items' => $this->log->data_items];
    }
}
