<?php

namespace Sahmati\Laravel\Processors;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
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
        if ($n === null || $n->status === 'delivered') {
            return;
        }
        $n->increment('attempts');

        $notify = config("sahmati.processors.{$n->processor}.notify", []);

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
            $n->update(['last_error' => mb_substr($e->getMessage(), 0, 2000)]);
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
        $n->update(['status' => 'delivered', 'delivered_at' => now(), 'last_error' => null, 'payload' => $payload]);
    }

    public function failed(?Throwable $e): void
    {
        $n = ProcessorNotification::query()->find($this->notificationId);
        if ($n !== null) {
            $n->update(['status' => 'failed', 'last_error' => mb_substr((string) $e?->getMessage(), 0, 2000)]);
            event(new ProcessorNotificationFailed($n));
        }
    }

    private function webhook(ProcessorNotification $n, array $notify): void
    {
        $body = json_encode($n->payload + ['delivery_id' => $n->id], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = (string) now()->getTimestamp();
        $headers = ['X-Sahmati-Event' => $n->event, 'X-Sahmati-Delivery' => $n->id, 'X-Sahmati-Timestamp' => $timestamp];
        if (! empty($notify['secret'])) {
            $headers['X-Sahmati-Signature'] = ProcessorNotifier::signature($notify['secret'], $timestamp, $body);
        }

        $response = Http::withHeaders($headers + (array) ($notify['headers'] ?? []))
            ->timeout((int) ($notify['timeout'] ?? 15))
            ->withBody($body, 'application/json')
            ->post($notify['webhook']);

        if (! $response->successful()) {
            throw new RuntimeException("Webhook returned HTTP {$response->status()}.");
        }
    }
}
