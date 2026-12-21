<?php

namespace Sahmati\Laravel\Events;

use Sahmati\Laravel\Models\Consent;
use Sahmati\Laravel\Support\PrincipalRef;

class ConsentGranted extends SahmatiEvent
{
    public const NAME = 'consent.granted';

    public function __construct(PrincipalRef $principal, public readonly Consent $record)
    {
        parent::__construct($principal);
    }

    protected function payload(): array
    {
        return [
            'purpose' => $this->record->purpose_key,
            'notice_id' => $this->record->notice_id,
            'actor' => $this->record->actor,
        ];
    }
}
