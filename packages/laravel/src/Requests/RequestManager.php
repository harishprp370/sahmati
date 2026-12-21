<?php

namespace Sahmati\Laravel\Requests;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Support\Facades\DB;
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
use Sahmati\Laravel\Models\Nominee;
use Sahmati\Laravel\PersonalData\PersonalDataRegistry;
use Sahmati\Laravel\Principals\PrincipalManager;
use Sahmati\Laravel\Purposes\PurposeRegistry;
use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Rights requests: access, correction, completion, update, erasure, grievance, nomination
 * (s.11–14, Rules 9 and 14; spec rules R-1 … R-8).
 */
class RequestManager
{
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

        $request = DataRequest::query()->create($ref->columns() + [
            'type' => $type,
            'status' => 'open',
            'actor' => $actor,
            'identity_method' => $identityMethod,
            'details' => $details ?: null,
            'due_at' => now()->addDays($this->responseDays()),
        ]);

        $this->events->dispatch(new RequestOpened($ref, $request));

        if ($type === 'erasure') {
            $this->principals->set($ref, ['restricted_at' => now()]);   // R-2
            $this->events->dispatch(new PrincipalRestricted($ref, $request));
        }

        return $request;
    }

    /** Mark as being worked on. */
    public function start(DataRequest|string $request): DataRequest
    {
        $request = $this->find($request);
        $request->update(['status' => 'in_progress']);

        return $request;
    }

    /**
     * Complete a request (R-3, R-4, R-5, R-8). Access and erasure are done here;
     * for correction/update/completion/grievance the app makes the change, then calls this.
     */
    public function complete(DataRequest|string $request, array $response = []): DataRequest
    {
        $request = $this->find($request);
        $ref = new PrincipalRef($request->principal_type, $request->principal_id);
        $holds = [];

        DB::transaction(function () use ($request, $ref, &$response, &$holds) {
            match ($request->type) {
                'access' => $response['export'] = $this->export($ref),
                'erasure' => $holds = $this->erase($ref, $response),
                'nomination' => $this->addNominee($ref, $request->details ?? []),
                default => null,
            };

            $request->update([
                'status' => 'completed',
                'response' => $this->withContact($response + ($holds ? ['holds' => $holds] : [])),
                'completed_at' => now(),
            ]);
        });

        $this->events->dispatch(new RequestCompleted($ref, $request, $holds));

        return $request;
    }

    /** Reject with a reason (R-6, s.15). */
    public function reject(DataRequest|string $request, ?string $reason, ?string $note = null): DataRequest
    {
        if ($reason === null || ! in_array($reason, DataRequest::REJECT_REASONS, true)) {
            throw SahmatiException::make(SahmatiException::REJECT_NEEDS_REASON,
                'A rejection needs a reason: '.implode(', ', DataRequest::REJECT_REASONS).' (R-6).');
        }

        $request = $this->find($request);
        $request->update([
            'status' => 'rejected',
            'rejected_reason' => $reason,
            'rejected_note' => $note,
            'response' => $this->withContact(['reason' => $reason, 'note' => $note]),
        ]);

        $this->events->dispatch(new RequestRejected(new PrincipalRef($request->principal_type, $request->principal_id), $request));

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

        $this->logger->log($ref, 'export', null, 'sahmati/export');   // L-2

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

        foreach ($late as $request) {
            $request->update(['overdue_notified_at' => now()]);
            $this->events->dispatch(new RequestOverdue(new PrincipalRef($request->principal_type, $request->principal_id), $request));
        }

        return $late->count();
    }

    public function find(DataRequest|string $request): DataRequest
    {
        return $request instanceof DataRequest ? $request : DataRequest::query()->findOrFail($request);
    }

    /** @return list<array> holds kept */
    private function erase(PrincipalRef $ref, array &$response): array
    {
        $erased = $this->personalData->erase($ref);
        $active = $this->holds->active($ref);

        if ($active->isEmpty()) {
            $this->principals->set($ref, ['anonymised_at' => now()]);
        }

        $response['erased'] = $erased;
        $this->events->dispatch(new PrincipalErased($ref, $erased, $this->allProcessors()));

        return $this->holds->describe($active);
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
}
