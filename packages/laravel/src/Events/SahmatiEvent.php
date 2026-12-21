<?php

namespace Sahmati\Laravel\Events;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;
use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Base for all Sahmati events. NAME is the canonical spec name (spec/events.md).
 */
abstract class SahmatiEvent
{
    use Dispatchable;

    public const NAME = '';

    public readonly CarbonImmutable $at;

    public function __construct(public readonly ?PrincipalRef $principal = null)
    {
        $this->at = CarbonImmutable::now();
    }

    public function name(): string
    {
        return static::NAME;
    }

    /** Extra payload fields for this event. */
    protected function payload(): array
    {
        return [];
    }

    public function toArray(): array
    {
        return array_filter([
            'event' => $this->name(),
            'at' => $this->at->toIso8601ZuluString(),
            'principal' => $this->principal?->toArray(),
        ], fn ($v) => $v !== null) + $this->payload();
    }
}
