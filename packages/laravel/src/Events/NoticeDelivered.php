<?php

namespace Sahmati\Laravel\Events;

use Sahmati\Laravel\Models\NoticeDelivery;
use Sahmati\Laravel\Support\PrincipalRef;

class NoticeDelivered extends SahmatiEvent
{
    public const NAME = 'notice.delivered';

    public function __construct(PrincipalRef $principal, public readonly NoticeDelivery $delivery)
    {
        parent::__construct($principal);
    }

    protected function payload(): array
    {
        return ['notice_id' => $this->delivery->notice_id, 'channel' => $this->delivery->channel];
    }
}
