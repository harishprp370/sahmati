<?php

namespace Sahmati\Laravel\Events;

use Sahmati\Laravel\Models\Consent;
use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Fired on withdrawal (C-9). Listen to this to stop processing and tell
 * the listed processors to stop too (s.6(6)).
 */
class ConsentWithdrawn extends SahmatiEvent
{
    public const NAME = 'consent.withdrawn';

    /** @param list<string> $processors */
    public function __construct(PrincipalRef $principal, public readonly Consent $record, public readonly array $processors)
    {
        parent::__construct($principal);
    }

    protected function payload(): array
    {
        return [
            'purpose' => $this->record->purpose_key,
            'processors' => $this->processors,
        ];
    }
}
