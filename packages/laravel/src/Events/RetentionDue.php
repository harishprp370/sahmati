<?php

namespace Sahmati\Laravel\Events;

use Sahmati\Laravel\Support\PrincipalRef;

class RetentionDue extends SahmatiEvent
{
    public const NAME = 'retention.due';

    public function __construct(PrincipalRef $principal, public readonly string $purpose, public readonly string $consentId)
    {
        parent::__construct($principal);
    }

    protected function payload(): array
    {
        return ['purpose' => $this->purpose];
    }
}
