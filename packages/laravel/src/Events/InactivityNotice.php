<?php

namespace Sahmati\Laravel\Events;

use Carbon\CarbonImmutable;
use Sahmati\Laravel\Support\PrincipalRef;

class InactivityNotice extends SahmatiEvent
{
    public const NAME = 'principal.inactivity_notice';

    public function __construct(PrincipalRef $principal, public readonly \DateTimeInterface $eraseAt)
    {
        parent::__construct($principal);
    }

    protected function payload(): array
    {
        return ['erase_at' => CarbonImmutable::instance($this->eraseAt)->toIso8601ZuluString()];
    }
}
