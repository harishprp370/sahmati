<?php

namespace Sahmati\Laravel\Requests;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Carries out an erasure request source by source, outside any database transaction (R-3).
 * Sources that finished are not run again on a retry; the request completes when all are done.
 */
class RunErasure implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(public string $requestId) {}

    public function handle(RequestManager $requests): void
    {
        $requests->runErasure($this->requestId);
    }
}
