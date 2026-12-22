<?php

namespace Sahmati\Laravel\Requests;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Sahmati\Laravel\Consent\ConsentLedger;
use Sahmati\Laravel\Events\PrincipalErased;
use Sahmati\Laravel\Events\PrincipalRestricted;
use Sahmati\Laravel\Events\RequestCompleted;
use Sahmati\Laravel\Events\RequestOpened;
use Sahmati\Laravel\Events\RequestOverdue;
use Sahmati\Laravel\Events\RequestRejected;
use Sahmati\Laravel\Exceptions\SahmatiException;
use Sahmati\Laravel\Holds\HoldManager;
use Sahmati\Laravel\Logs\ProcessingLogger;
use Sahmati\Laravel\Models\DataRequest;
use Sahmati\Laravel\Models\Erasure;
use Sahmati\Laravel\Models\Marker;
use Sahmati\Laravel\Models\Nominee;
use Sahmati\Laravel\Models\PrincipalState;
use Sahmati\Laravel\PersonalData\PersonalDataRegistry;
use Sahmati\Laravel\Principals\PrincipalManager;
use Sahmati\Laravel\Processors\ProcessorNotifier;
use Sahmati\Laravel\Purposes\PurposeRegistry;
use Sahmati\Laravel\Support\PrincipalRef;
use Throwable;

/**
 * Rights requests: access, correction, completion, update, erasure, grievance, nomination
 * (s.11–14, Rules 9 and 14; spec rules R-1 … R-8).
 */
class RequestManager
{
    private const EXPORTS_MARKER = 'requests.exports_expired_until';

    public function __construct(
        private Config $config,
        private Dispatcher $events,
        private PrincipalManager $principals,
        private PersonalDataRegistry $personalData,
        private HoldManager $holds,
        private ProcessingLogger $logger,
        private ConsentLedger $consents,
        private PurposeRegistry $purposes,
    ) {}

    /**
     * Open a request. The app verifies identity first and says how (D-022).
     *
     * @param  string  $identityMethod  e.g. 'session', 'otp', 'id_document'
     * @param  array  $details  e.g. fields to correct; for nomination: ['name' => ..., 'contact' => ...]
     */
    public function open(
        Eloquent|PrincipalRef|array $principal,
        string $type,
        string $identityMethod,
        array $details = [],
        string $actor = 'self',
    ): DataRequest {
        if (! in_array($type, DataRequest::TYPES, true)) {
            throw new InvalidArgumentException("Unknown request type '{$type}'.");
        }
        $ref = PrincipalRef::from($principal);
        $max = max(1, (int) $this->config->get('sahmati.requests.max_open', 10));
        $perDay = max(1, (int) $this->config->get('sahmati.requests.max_per_day', 20));
        $this->principals->set($ref, []);   // the state row exists before the transaction

        // The request and the restriction are saved together (R-2); events go out after commit.
        $request = DB::transaction(function () use ($ref, $type, $actor, $identityMethod, $details, $max, $perDay) {
            // R-9: a cap on open requests per person, so one account can't flood the queue. The
            // person's state row is locked first, so parallel opens count one after another.
            PrincipalState::query()->where($ref->columns())->lockForUpdate()->first();
            if (DataRequest::query()->where($ref->columns())->whereNotIn('status', ['completed', 'rejected'])->count() >= $max) {
                throw SahmatiException::make(SahmatiException::TOO_MANY_OPEN_REQUESTS,
                    "This person already has {$max} open requests; close some before opening more (R-9).");
            }
            // Access requests close at once, so R-9 alone never stops a loop that stores a full
            // export each time: also cap how many one person opens a day.
            if (DataRequest::query()->where($ref->columns())->where('created_at', '>', now()->subDay())->count() >= $perDay) {
                throw SahmatiException::make(SahmatiException::TOO_MANY_OPEN_REQUESTS,
                    "This person has opened {$perDay} requests in the last 24 hours; try again later.");
            }
            // R-10: one erasure at a time, so data is erased and processors are told once.
            if ($type === 'erasure') {
                $open = DataRequest::query()->where($ref->columns())->where('type', 'erasure')->whereNotIn('status', ['completed', 'rejected'])->value('id');
                if ($open !== null) {
                    throw SahmatiException::make(SahmatiException::ERASURE_ALREADY_OPEN, "This person already has an open erasure request ({$open}) (R-10).");
                }
            }
            $request = DataRequest::query()->create($ref->columns() + [
                'type' => $type,
                'status' => 'open',
                'actor' => $actor,
                'identity_method' => $identityMethod,
                'details' => $details ?: null,
                'due_at' => now()->addDays($this->responseDays()),
            ]);
            if ($type === 'erasure') {
                $this->principals->set($ref, ['restricted_at' => now()]);   // R-2
            }

            return $request;
        });

        $this->events->dispatch(new RequestOpened($ref, $request));
        if ($type === 'erasure') {
            $this->events->dispatch(new PrincipalRestricted($ref, $request));
        }

        return $request;
    }

    /** Mark as being worked on. `$by`: your staff reference, saved as `handled_by`. */
    public function start(DataRequest|string $request, ?string $by = null): DataRequest
    {
        // Never reopen a closed request: that would let an erasure run twice.
        return DB::transaction(function () use ($request, $by) {
            $fresh = $this->lockOpen($this->find($request));
            $fresh->update(['status' => 'in_progress'] + $this->handler($by));

            return $fresh;
        });
    }

    /**
     * Complete a request (R-3, R-4, R-5, R-8). Access and erasure are done here;
     * for correction/update/completion/grievance the app makes the change, then calls this.
     */
    public function complete(DataRequest|string $request, array $response = [], ?string $by = null): DataRequest
    {
        $request = $this->find($request);
        if ($request->isClosed()) {
            throw SahmatiException::make(SahmatiException::REQUEST_CLOSED, "Request {$request->id} is already {$request->status}.");
        }
        if ($request->type === 'erasure') {
            $ref = new PrincipalRef($request->principal_type, $request->principal_id);
            if (! $this->personalData->canErase($ref)) {
                throw SahmatiException::make(SahmatiException::NO_ERASURE_SOURCE,
                    "No registered personal data source can erase data of principal type '{$ref->type}'; the request stays open.");
            }

            return $this->startErasure($request, $response, $by);
        }

        $ref = new PrincipalRef($request->principal_type, $request->principal_id);
        // Build the export before taking the row lock: it may call other systems over HTTP.
        if ($request->type === 'access') {
            $response['export'] = $this->export($ref);
        }

        DB::transaction(function () use (&$request, $ref, $response, $by) {
            $request = $this->lockOpen($request);
            if ($request->type === 'nomination') {
                $this->addNominee($ref, $request->details ?? []);
            }
            $request->update([
                'status' => 'completed',
                'response' => $this->withContact($response),
                'completed_at' => now(),
            ] + $this->handler($by));
        });

        $this->events->dispatch(new RequestCompleted($ref, $request, []));

        return $request;
    }

    /**
     * Erasure: mark the request in progress and hand it to the RunErasure job. On the sync
     * queue it finishes before this returns; on a real queue it completes in the background.
     * Calling complete() again on a stuck request retries only the sources that failed.
     */
    private function startErasure(DataRequest $request, array $response, ?string $by = null): DataRequest
    {
        DB::transaction(function () use (&$request, $response, $by) {
            $request = $this->lockOpen($request);
            $progress = $request->progress ?? [];
            $progress['response'] = $response + ($progress['response'] ?? []);
            $progress['sources'] ??= [];
            unset($progress['failed_at'], $progress['failed_error']);   // a new attempt (RunErasure::failed)
            $request->update(['status' => 'in_progress', 'progress' => $progress] + $this->handler($by));
        });

        RunErasure::dispatch($request->id);

        return $request->fresh();
    }

    /** Body of the RunErasure job. */
    public function runErasure(string $requestId): void
    {
        $request = $this->find($requestId);
        if ($request->isClosed()) {
            return;
        }
        $ref = new PrincipalRef($request->principal_type, $request->principal_id);
        $notifier = app(ProcessorNotifier::class);

        // Claimed under a lock on the request row, and saved in the same transaction as the
        // generation bump, so two runs (a queued retry and a press of Complete) or a crash
        // between the two writes can never start this erasure twice (H-6).
        $progress = DB::transaction(function () use ($requestId, $ref, $notifier) {
            /** @var DataRequest $locked */
            $locked = DataRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();
            $progress = $locked->progress ?? ['sources' => []];
            // Processors need to know who to erase. Capture that once, before anything is erased,
            // and keep it (encrypted) so a retry doesn't read it from data that's already anonymised.
            $first = ! array_key_exists('identifiers', $progress);
            if ($first) {
                $progress['identifiers'] = $notifier->capture($ref);
            }
            // Each request is a new erasure (H-6); retries keep its generation.
            if (! isset($progress['generation'])) {
                $progress['generation'] = $first
                    ? $this->principals->startErasure($ref)
                    : (int) $this->principals->state($ref)?->erasure_generation;
                $locked->update(['progress' => $progress]);
            }

            return $progress;
        });
        $notifier->restore($ref, (array) $progress['identifiers']);
        $request->refresh();

        $failure = null;
        foreach ($this->personalData->names() as $name) {
            if (($progress['sources'][$name]['status'] ?? null) === 'done') {
                continue;
            }
            try {
                $this->personalData->eraseSource($name, $ref, (int) $progress['generation'], $request->id);
                $progress['sources'][$name] = ['status' => 'done', 'at' => now()->toIso8601ZuluString()];
            } catch (Throwable $e) {
                $progress['sources'][$name] = ['status' => 'failed', 'error' => Str::limit($e->getMessage(), 500), 'at' => now()->toIso8601ZuluString()];
                $failure ??= $e;
            }
            $request->update(['progress' => $progress]);   // outside any transaction: progress survives a crash
        }

        if ($failure !== null) {
            throw $failure;   // the queue retries; finished sources are skipped next time
        }

        try {
            $this->finishErasure($request, $ref, $progress);
        } catch (SahmatiException $e) {
            if ($e->errorCode !== SahmatiException::REQUEST_CLOSED) {
                throw $e;
            }
            // Another worker finished it first.
        }
    }

    private function finishErasure(DataRequest $request, PrincipalRef $ref, array $progress): void
    {
        $erased = Erasure::query()->where('request_id', $request->id)->orderBy('id')->pluck('resource')->all();
        $holds = [];

        DB::transaction(function () use (&$request, $ref, $progress, $erased, &$holds) {
            // Saved with the completion (PN-4): s.8(7)(b) survives a crash after commit.
            app(ProcessorNotifier::class)->queue($ref, $this->allProcessors(), 'principal.erased', ['instruction' => 'erase']);
            $request = $this->lockOpen($request);
            $active = $this->holds->active($ref);
            if ($active->isEmpty()) {
                $this->principals->set($ref, ['anonymised_at' => now()]);
            }
            $this->wipeExports($ref);
            $holds = $this->holds->describe($active);

            $request->update([
                'status' => 'completed',
                'response' => $this->withContact(($progress['response'] ?? []) + ['erased' => $erased] + ($holds ? ['holds' => $holds] : [])),
                'completed_at' => now(),
                'progress' => ['sources' => $progress['sources'] ?? []],   // identifiers are no longer needed
            ]);
            $this->principals->scrub($ref);   // H-7, after the request is closed so its own details go too
        });

        // Events go out only after the data is committed (processors may act on them).
        $this->events->dispatch(new PrincipalErased($ref, $erased, $this->allProcessors()));
        $this->events->dispatch(new RequestCompleted($ref, $request, $holds));
    }

    /** Reject with a reason (R-6, s.15). */
    /**
     * Reject with a reason (R-6). A rejected erasure lifts the restriction. An erasure that has
     * started (some data may already be gone) can't be rejected: finish it with complete().
     */
    public function reject(DataRequest|string $request, ?string $reason, ?string $note = null, ?string $by = null): DataRequest
    {
        if ($reason === null || ! in_array($reason, DataRequest::REJECT_REASONS, true)) {
            throw SahmatiException::make(SahmatiException::REJECT_NEEDS_REASON,
                'A rejection needs a reason: '.implode(', ', DataRequest::REJECT_REASONS).' (R-6).');
        }

        $ref = null;
        DB::transaction(function () use (&$request, $reason, $note, $by, &$ref) {
            $request = $this->lockOpen($this->find($request));
            if ($request->type === 'erasure' && $request->progress !== null) {
                throw SahmatiException::make(SahmatiException::ERASURE_STARTED,
                    "Erasure request {$request->id} has started erasing data; finish it with complete() (R-6).");
            }
            $ref = new PrincipalRef($request->principal_type, $request->principal_id);

            $request->update([
                'status' => 'rejected',
                'rejected_reason' => $reason,
                'rejected_note' => $note,
                'response' => $this->withContact(['reason' => $reason, 'note' => $note]),
            ] + $this->handler($by));

            // A rejected erasure must not lead to erasure: lift the restriction
            // unless another erasure request is still open.
            if ($request->type === 'erasure' && ! $this->hasOpenErasure($ref)) {
                $this->principals->set($ref, ['restricted_at' => null]);
            }
        });

        $this->events->dispatch(new RequestRejected($ref, $request));

        return $request;
    }

    /**
     * Everything Sahmati knows about the person, for an access request (s.11, R-4).
     */
    public function export(Eloquent|PrincipalRef|array $principal): array
    {
        $ref = PrincipalRef::from($principal);

        $bundle = [
            'principal' => $ref->toArray(),
            'generated_at' => now()->toIso8601ZuluString(),
            'personal_data' => $this->personalData->export($ref),
            'processing' => [
                'purposes' => collect(array_keys($this->purposes->all()))->mapWithKeys(fn ($key) => [$key => [
                    'name' => $this->purposes->get($key)['name'],
                    'basis' => $this->purposes->get($key)['basis'],
                    'data_items' => $this->purposes->get($key)['data_items'],
                    'consent' => $this->purposes->isConsentBased($key) ? $this->consents->state($ref, $key) : null,
                ]])->all(),
                'consent_history' => $this->consents->history($ref)->map(fn ($c) => $c->only([
                    'purpose_key', 'action', 'actor', 'source', 'notice_id', 'at',
                ]))->all(),
            ],
            'shared_with' => $this->logger->sharingFor($ref)->map(fn ($s) => $s->only([
                'recipient_id', 'recipient_kind', 'data_items', 'purpose_key', 'at',
            ]))->all(),
            'contact' => $this->config->get('sahmati.contact'),
        ];

        $this->logger->log($ref, 'export', null);   // L-2 (no resource: an export is not data to hold)

        return $bundle;
    }

    /**
     * Emit request.overdue once per late request (R-7).
     *
     * @return int number of newly overdue requests
     */
    public function checkDeadlines(): int
    {
        $late = DataRequest::query()
            ->whereNotIn('status', ['completed', 'rejected'])
            ->where('due_at', '<', now())
            ->whereNull('overdue_notified_at')
            ->get();

        $fired = 0;
        foreach ($late as $request) {
            // Claim it with a conditional update so two servers don't both fire.
            $won = DataRequest::query()->whereKey($request->getKey())->whereNull('overdue_notified_at')
                ->update(['overdue_notified_at' => now()]) === 1;
            if ($won) {
                $this->events->dispatch(new RequestOverdue(new PrincipalRef($request->principal_type, $request->principal_id), $request));
                $fired++;
            }
        }

        return $fired;
    }

    public function hasOpenErasure(PrincipalRef $ref): bool
    {
        return DataRequest::query()->where($ref->columns())->where('type', 'erasure')
            ->whereNotIn('status', ['completed', 'rejected'])->exists();
    }

    /** Re-read the row with a lock and refuse to act on a closed request. */
    private function lockOpen(DataRequest $request): DataRequest
    {
        $fresh = DataRequest::query()->lockForUpdate()->findOrFail($request->getKey());
        if ($fresh->isClosed()) {
            throw SahmatiException::make(SahmatiException::REQUEST_CLOSED,
                "Request {$fresh->id} is already {$fresh->status}.");
        }

        return $fresh;
    }

    public function find(DataRequest|string $request): DataRequest
    {
        return $request instanceof DataRequest ? $request : DataRequest::query()->findOrFail($request);
    }

    /**
     * Access exports are copies of the person's data: replace those completed more than
     * requests.export_days ago with an 'expired' marker (review 2.4). Only exports that became due
     * since the last run are read.
     */
    public function expireExports(): int
    {
        $cutoff = now()->subDays(max(1, (int) $this->config->get('sahmati.requests.export_days', 30)));
        $since = Marker::query()->where('key', self::EXPORTS_MARKER)->value('at');
        $count = 0;
        DataRequest::query()->where('type', 'access')->where('status', 'completed')->whereNotNull('response')
            ->where('completed_at', '<=', $cutoff)
            ->when($since !== null, fn ($q) => $q->where('completed_at', '>', $since))
            ->lazyById(500)
            ->each(function (DataRequest $r) use (&$count) {
                if (in_array($r->response['export'] ?? null, ['erased', 'expired'], true)) {
                    return;
                }
                $r->update(['response' => $this->withContact(['export' => 'expired'])]);
                $count++;
            });
        Marker::query()->upsert([[
            'id' => (string) Str::ulid(), 'key' => self::EXPORTS_MARKER, 'at' => $cutoff, 'created_at' => now(), 'updated_at' => now(),
        ]], ['key'], ['at', 'updated_at']);

        return $count;
    }

    /** Earlier access exports hold copies of the data: wipe them too. */
    private function wipeExports(PrincipalRef $ref): void
    {
        DataRequest::query()->where($ref->columns())->where('type', 'access')->whereNotNull('response')
            ->get()->each(fn (DataRequest $r) => $r->update(['response' => $this->withContact(['export' => 'erased'])]));
    }

    private function addNominee(PrincipalRef $ref, array $details): void
    {
        if (blank($details['name'] ?? null) || blank($details['contact'] ?? null)) {
            throw new InvalidArgumentException('A nomination needs details.name and details.contact (s.14).');
        }

        Nominee::query()->create($ref->columns() + [
            'name' => $details['name'],
            'contact' => $details['contact'],
            'added_at' => now(),
        ]);
    }

    private function withContact(array $response): array
    {
        return ['contact' => $this->config->get('sahmati.contact')] + $response;   // R-5, Rule 9
    }

    private function responseDays(): int
    {
        return max(1, min(90, (int) $this->config->get('sahmati.requests.response_days', 30)));
    }

    /** @return list<string> */
    private function allProcessors(): array
    {
        return array_map('strval', array_keys($this->config->get('sahmati.processors', [])));
    }

    /** @return array<string, string> */
    private function handler(?string $by): array
    {
        return $by !== null && $by !== '' ? ['handled_by' => $by] : [];
    }
}
