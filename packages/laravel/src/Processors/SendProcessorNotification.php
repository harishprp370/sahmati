<?php

namespace Sahmati\Laravel\Processors;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Sahmati\Laravel\Events\ProcessorNotificationFailed;
use Sahmati\Laravel\Models\ProcessorNotification;
use Throwable;

/** Sends one processor notification. Retries with backoff; logs every attempt. */
class SendProcessorNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 6;

    public function __construct(public string $notificationId) {}

    /** 1 min, 5 min, 15 min, 1 h, 6 h */
    public function backoff(): array
    {
        return [60, 300, 900, 3600, 21600];
    }

    public function handle(): void
    {
        $n = ProcessorNotification::query()->find($this->notificationId);
        if ($n === null) {
            return;
        }
        $notify = config("sahmati.processors.{$n->processor}.notify", []);

        // Claim the row: a duplicate job (or one for a row already delivered or failed) finds it
        // taken and does nothing, so one notification is sent once at a time.
        $now = now();
        $claimed = ProcessorNotification::query()->whereKey($n->id)->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('claimed_until')->orWhere('claimed_until', '<', $now))
            ->update([
                'claimed_until' => $now->copy()->addSeconds(max(120, (int) ($notify['timeout'] ?? 15) + 60)),
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => $now,
            ]);
        if ($claimed !== 1) {
            return;
        }
        $n->refresh();

        try {
            if (isset($notify['webhook'])) {
                $this->webhook($n, $notify);
            } elseif (isset($notify['class'])) {
                $handler = app($notify['class']);
                if (! $handler instanceof Notifier) {
                    throw new RuntimeException("{$notify['class']} must implement ".Notifier::class);
                }
                $handler->notify($n);
            } else {
                throw new RuntimeException("Processor '{$n->processor}' has no notify setting any more.");
            }
        } catch (Throwable $e) {
            // Release the claim and say when the retry is due, so `sahmati:processors --stuck`
            // can tell a row waiting for its retry from one whose job was lost.
            $backoff = $this->backoff();
            ProcessorNotification::query()->whereKey($n->id)->where('status', 'pending')->update([
                'last_error' => mb_substr($e->getMessage(), 0, 2000),
                'claimed_until' => null,
                'next_attempt_at' => now()->addSeconds($backoff[min($n->attempts, count($backoff)) - 1] ?? end($backoff)),
            ]);
            if ($this->job === null || $this->job->getConnectionName() === 'sync') {
                // No real queue: don't break the user's request; record it and stop.
                $this->failed($e);

                return;
            }
            throw $e;   // let the queue retry
        }

        // Delivered: keep the proof, drop identifiers (they are personal data).
        $payload = $n->payload;
        unset($payload['identifiers']);
        $n->status = 'delivered';
        $n->fill(['delivered_at' => now(), 'last_error' => null, 'payload' => $payload, 'claimed_until' => null, 'next_attempt_at' => null]);
        // Only a pending row becomes delivered (the payload cast encrypts, so the model saves it).
        if (ProcessorNotification::query()->whereKey($n->id)->where('status', 'pending')->update(['status' => 'delivered']) === 1) {
            $n->save();
        }
    }

    public function failed(?Throwable $e): void
    {
        // Never turns a delivered row into failed: that would destroy the proof it was sent.
        $updated = ProcessorNotification::query()->whereKey($this->notificationId)->where('status', 'pending')->update([
            'status' => 'failed',
            'claimed_until' => null,
            'last_error' => mb_substr((string) $e?->getMessage(), 0, 2000),
        ]);
        $n = ProcessorNotification::query()->find($this->notificationId);
        if ($updated === 1 && $n !== null) {
            event(new ProcessorNotificationFailed($n));
        }
    }

    private function webhook(ProcessorNotification $n, array $notify): void
    {
        $body = json_encode($n->payload + ['delivery_id' => $n->id], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = (string) now()->getTimestamp();
        if (empty($notify['secret'])) {
            // Never send personal data unsigned: the processor could not tell it from a forgery.
            throw new RuntimeException("Processor '{$n->processor}' has a webhook but no notify.secret; not sent.");
        }
        $headers = ['X-Sahmati-Event' => $n->event, 'X-Sahmati-Delivery' => $n->id, 'X-Sahmati-Timestamp' => $timestamp,
            'X-Sahmati-Signature' => ProcessorNotifier::signature($notify['secret'], $timestamp, $body)];

        $response = Http::withHeaders($headers + (array) ($notify['headers'] ?? []))
            ->timeout((int) ($notify['timeout'] ?? 15))
            ->withBody($body, 'application/json')
            ->post($notify['webhook']);

        if (! $response->successful()) {
            throw new RuntimeException("Webhook returned HTTP {$response->status()}.");
        }
    }
}
