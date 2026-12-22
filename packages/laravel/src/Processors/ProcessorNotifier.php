<?php

namespace Sahmati\Laravel\Processors;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Str;
use Sahmati\Laravel\Models\ProcessorNotification;
use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Tells processors (s.2(k)) when a person withdraws consent (s.6(6)) or is erased (s.8(7)(b)).
 *
 * config('sahmati.processors.mailer.notify') = ['webhook' => 'https://...', 'secret' => env('MAILER_SECRET')]
 *                                           or ['class' => App\Privacy\TellMailer::class]   // implements Notifier
 *
 * The rows are written in the same transaction as the withdrawal or erasure (PN-4), sends are
 * queued after commit with retries, and every attempt is logged in processor_notifications.
 * Rows whose job was never queued (the process stopped after commit) are sent by sendStuck().
 */
class ProcessorNotifier
{
    private ?Closure $identify = null;

    /** @var array<string, array> identifiers captured just before erasure */
    private array $captured = [];

    public function __construct(private Config $config) {}

    /**
     * What processors need to find the person in their own system, e.g. their email.
     * Called before erasure, so the values still exist.
     *
     *   Sahmati::processors()->identifyUsing(fn (PrincipalRef $ref, string $processor) => ['email' => User::find($ref->id)?->email]);
     */
    public function identifyUsing(Closure $callback): self
    {
        $this->identify = $callback;

        return $this;
    }

    /**
     * Remember identifiers before the data is erased.
     *
     * @return array<string, array> processor key => identifiers (store these to survive a retry)
     */
    public function capture(PrincipalRef $ref): array
    {
        $ids = [];
        if ($this->identify !== null) {
            foreach ($this->configured() as $key => $processor) {
                $ids[$key] = $this->captured["{$ref->type}|{$ref->id}|{$key}"] ??= (array) ($this->identify)($ref, $key);
            }
        }

        return $ids;
    }

    /** Put back identifiers captured earlier (e.g. by a previous attempt of an erasure job). */
    public function restore(PrincipalRef $ref, array $ids): void
    {
        foreach ($ids as $key => $values) {
            $this->captured["{$ref->type}|{$ref->id}|{$key}"] = (array) $values;
        }
    }

    /** Record the notifications (call inside the change's transaction), then send them on the queue after commit. */
    public function queue(PrincipalRef $ref, array $processorKeys, string $event, array $extra): array
    {
        $created = [];
        foreach ($processorKeys as $key) {
            $processor = $this->configured()[$key] ?? null;
            if ($processor === null) {
                continue;   // no notify setting: the app handles this processor itself
            }

            $notification = ProcessorNotification::query()->create($ref->columns() + [
                'processor' => $key,
                'event' => $event,
                'channel' => isset($processor['notify']['webhook']) ? 'webhook' : 'class',
                'payload' => [
                    'event' => $event,
                    'processor' => $key,
                    'principal' => $ref->toArray(),
                    'identifiers' => $this->identifiers($ref, $key),
                    'data_items' => $processor['data_items'] ?? [],
                    'at' => now()->toIso8601ZuluString(),
                ] + $extra,
            ]);

            dispatch(new SendProcessorNotification($notification->id))->afterCommit();
            $created[] = $notification;
        }

        return $created;
    }

    /**
     * Queue rows that were saved but never sent: still pending, no attempt, older than
     * $minutes (the process stopped between commit and queueing). Run from the scheduler.
     * Delivery is at least once; processors de-duplicate on delivery_id.
     */
    public function sendStuck(int $minutes = 15): int
    {
        $count = 0;
        $query = ProcessorNotification::query()->where('status', 'pending')->where('attempts', 0)
            ->where('created_at', '<', now()->subMinutes($minutes));
        foreach ($query->lazyById(500) as $n) {
            dispatch(new SendProcessorNotification($n->id));
            $count++;
        }

        return $count;
    }

    /** Send again everything that failed. */
    public function retryFailed(): int
    {
        $count = 0;
        foreach (ProcessorNotification::query()->where('status', 'failed')->lazyById(500) as $n) {
            $n->update(['status' => 'pending']);
            dispatch(new SendProcessorNotification($n->id));
            $count++;
        }

        return $count;
    }

    /** "sha256=<hex>" over "<timestamp>.<body>"; processors should reject old timestamps. */
    public static function signature(string $secret, string $timestamp, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /** @return array<string, array> processors with a notify setting */
    public function configured(): array
    {
        return array_filter((array) $this->config->get('sahmati.processors', []),
            fn ($p) => is_array($p) && (isset($p['notify']['webhook']) || isset($p['notify']['class'])));
    }

    private function identifiers(PrincipalRef $ref, string $key): array
    {
        $captureKey = "{$ref->type}|{$ref->id}|{$key}";
        if (isset($this->captured[$captureKey])) {
            return $this->captured[$captureKey];
        }

        return $this->identify ? (array) ($this->identify)($ref, $key) : [];
    }

    public static function deliveryId(): string
    {
        return (string) Str::ulid();
    }
}
