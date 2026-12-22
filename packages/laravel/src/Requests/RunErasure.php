<?php

namespace Sahmati\Laravel\Requests;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Sahmati\Laravel\Models\DataRequest;
use Throwable;

/**
 * Carries out an erasure request source by source, outside any database transaction (R-3).
 * Sources that finished are not run again on a retry; the request completes when all are done.
 */
class RunErasure implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** Seconds one attempt may run; the overlap lock below outlives it, so two never run at once. */
    public int $timeout = 1800;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(public string $requestId) {}

    /**
     * One run per request at a time: a queued retry and a press of Complete wait for each other
     * instead of erasing in parallel. Needs a cache store with locks (redis, database, file...).
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('sahmati-erasure:'.$this->requestId))->releaseAfter(30)->expireAfter(3600)];
    }

    public function handle(RequestManager $requests): void
    {
        $requests->runErasure($this->requestId);
    }

    /**
     * Every retry failed. The request stays in progress and the person stays restricted, so
     * nothing is erased by mistake; record why on the request (the staff console shows it) and
     * report it, so someone presses Complete again once the source is fixed.
     */
    public function failed(?Throwable $error): void
    {
        $request = DataRequest::query()->find($this->requestId);
        if ($request !== null && ! $request->isClosed()) {
            $progress = $request->progress ?? [];
            $progress['failed_at'] = now()->toIso8601ZuluString();
            $progress['failed_error'] = $error !== null ? mb_substr($error->getMessage(), 0, 500) : 'unknown';
            $request->update(['progress' => $progress]);
        }
        if ($error !== null) {
            report($error);
        }
    }
}
