<?php

namespace Sahmati\Laravel\Events;

use Sahmati\Laravel\Models\ProcessorNotification;
use Sahmati\Laravel\Support\PrincipalRef;

/** A processor could not be told after every retry. Someone must follow up by hand. */
class ProcessorNotificationFailed extends SahmatiEvent
{
    public const NAME = 'processor.notification_failed';

    public function __construct(public readonly ProcessorNotification $notification)
    {
        parent::__construct(new PrincipalRef($notification->principal_type, $notification->principal_id));
    }

    protected function payload(): array
    {
        return [
            'processor' => $this->notification->processor,
            'source_event' => $this->notification->event,
            'attempts' => $this->notification->attempts,
            'error' => $this->notification->last_error,
        ];
    }
}
