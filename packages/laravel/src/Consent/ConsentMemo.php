<?php

namespace Sahmati\Laravel\Consent;

use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Per-request memo for ConsentLedger::has(). Bound as a scoped instance, so Laravel
 * drops it between requests, queued jobs and Octane ticks. Within a request it is
 * cleared for a person on any write that can change the answer: a consent record,
 * their principal state (child flag, restriction) or one of their holds.
 */
class ConsentMemo
{
    /** @var array<string, array<string, bool>> */
    private array $results = [];

    public function get(PrincipalRef $ref, string $purpose): ?bool
    {
        return $this->results[self::key($ref)][$purpose] ?? null;
    }

    public function put(PrincipalRef $ref, string $purpose, bool $result): void
    {
        $this->results[self::key($ref)][$purpose] = $result;
    }

    /** @var array<string, array{0: \Sahmati\Laravel\Models\PrincipalState|null}> */
    private array $states = [];

    /** The person's state row, loaded once per request (null when they have none). */
    public function state(PrincipalRef $ref, callable $load): ?\Sahmati\Laravel\Models\PrincipalState
    {
        return ($this->states[self::key($ref)] ??= [$load()])[0];
    }

    public function forget(PrincipalRef $ref): void
    {
        unset($this->results[self::key($ref)], $this->states[self::key($ref)]);
    }

    public function flush(): void
    {
        $this->results = [];
        $this->states = [];
    }

    /** Clear the memo for whoever a model row belongs to (called from model events). */
    public static function forgetFor(object $model): void
    {
        if (app()->resolved(self::class)) {
            app(self::class)->forget(new PrincipalRef((string) $model->principal_type, (string) $model->principal_id));
        }
    }

    private static function key(PrincipalRef $ref): string
    {
        return $ref->type."\0".$ref->id;
    }
}
