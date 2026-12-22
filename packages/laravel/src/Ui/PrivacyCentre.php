<?php

namespace Sahmati\Laravel\Ui;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Sahmati\Laravel\Consent\ConsentLedger;
use Sahmati\Laravel\Models\Consent;
use Sahmati\Laravel\Models\DataRequest;
use Sahmati\Laravel\Notices\NoticeManager;
use Sahmati\Laravel\Principals\PrincipalManager;
use Sahmati\Laravel\Purposes\PurposeRegistry;
use Sahmati\Laravel\Requests\RequestManager;
use Sahmati\Laravel\Support\PrincipalRef;

/**
 * What the screens and the JSON API share, so both behave the same.
 */
class PrivacyCentre
{
    public function __construct(
        private Config $config,
        private PurposeRegistry $purposes,
        private ConsentLedger $consents,
        private NoticeManager $notices,
        private PrincipalManager $principals,
        private RequestManager $requests,
    ) {}

    /** Consent-based purposes the person can manage. @return list<string> */
    public function consentPurposes(): array
    {
        $keys = $this->config->get('sahmati.ui.consent_purposes')
            ?? array_keys($this->purposes->all());

        return array_values(array_filter($keys, fn ($k) => $this->purposes->exists($k) && $this->purposes->isConsentBased($k)));
    }

    /** @return list<string> */
    public function bannerPurposes(): array
    {
        return array_values(array_filter((array) $this->config->get('sahmati.ui.banner_purposes', []),
            fn ($k) => $this->purposes->exists($k) && $this->purposes->isConsentBased($k)));
    }

    /** @return list<string> */
    public function requestTypes(): array
    {
        return array_values(array_intersect((array) $this->config->get('sahmati.ui.request_types', []), DataRequest::TYPES));
    }

    public function overview(Eloquent|PrincipalRef|array $principal): array
    {
        $ref = PrincipalRef::from($principal);
        $isChild = $this->principals->isChild($ref);

        return [
            'principal' => $ref->toArray(),
            'is_child' => $isChild,
            'restricted' => $this->principals->isRestricted($ref),
            'contact' => $this->config->get('sahmati.contact'),
            'consents' => array_map(fn ($key) => [
                'purpose' => $key,
                'name' => $this->purposes->get($key)['name'],
                'description' => $this->purposes->get($key)['description'] ?? null,
                'data_items' => $this->purposes->get($key)['data_items'],
                'state' => $this->consents->state($ref, $key),
                'allowed' => $this->consents->has($ref, $key),
                'child_blocked' => $isChild && $this->purposes->blockedForChildren($key),
                'notice_id' => $this->notices->current($key)?->id,
            ], $this->consentPurposes()),
            'request_types' => $this->requestTypes(),
            'requests' => $this->requestsFor($ref, 50)->map(fn (DataRequest $r) => $this->requestSummary($r))->all(),   // the newest 50
        ];
    }

    /** Banner purposes and the person's choices (spec/http.md GET /banner). */
    public function bannerState(Eloquent|PrincipalRef|array $principal): array
    {
        $ref = PrincipalRef::from($principal);
        $purposes = array_map(fn ($key) => [
            'purpose' => $key,
            'name' => $this->purposes->get($key)['name'],
            'description' => $this->purposes->get($key)['description'] ?? null,
            'data_items' => $this->purposes->get($key)['data_items'],
            'state' => $this->consents->state($ref, $key),
            'notice_id' => $this->notices->current($key)?->id,
        ], $this->bannerPurposes());

        return [
            'purposes' => $purposes,
            'decided' => $purposes !== [] && ! in_array('none', array_column($purposes, 'state'), true),
            'withdraw_url' => $this->config->get('sahmati.urls.withdraw'),
        ];
    }

    /** @return Collection<int, Consent> oldest first: the newest 500 records */
    public function history(Eloquent|PrincipalRef|array $principal): Collection
    {
        return $this->consents->history($principal, limit: 500);
    }

    /**
     * grant | withdraw | deny, with proof details from the request. $noticeId is the notice the
     * person was shown (a grant cites it; without one, the purpose's current notice).
     */
    public function setConsent(Eloquent|PrincipalRef|array $principal, string $purpose, string $action, Request $request, string $source = 'privacy_centre', ?string $noticeId = null): void
    {
        abort_unless(in_array($purpose, [...$this->consentPurposes(), ...$this->bannerPurposes()], true), 404);
        $options = ['source' => $source, 'ip' => $request->ip(), 'user_agent' => substr((string) $request->userAgent(), 0, 255)];

        match ($action) {
            'grant' => $this->consents->grant($principal, $purpose, $options + array_filter(['notice_id' => $noticeId])),
            'deny' => $this->consents->deny($principal, $purpose, $options),
            'withdraw' => $this->consents->withdraw($principal, $purpose, $options),
            default => abort(422, 'action must be grant, deny or withdraw'),
        };
    }

    /**
     * Record a whole form of choices: ticked purposes are granted, the rest denied.
     *
     * @param  list<string>  $offered
     * @param  list<string>  $chosen
     * @param  array<string, string>  $noticeIds  purpose => the notice shown
     */
    public function recordChoices(Eloquent|PrincipalRef|array $principal, array $offered, array $chosen, Request $request, string $source = 'web', array $noticeIds = []): void
    {
        // All or nothing (review 2.18): every choice is checked before any is saved, and they are
        // saved in one transaction.
        foreach ($offered as $purpose) {
            $grant = in_array($purpose, $chosen, true);
            $this->consents->check($principal, $purpose, $grant ? 'grant' : 'deny', array_filter(['notice_id' => $grant ? ($noticeIds[$purpose] ?? null) : null]));
        }
        DB::transaction(function () use ($principal, $offered, $chosen, $request, $source, $noticeIds) {
            $options = ['source' => $source, 'ip' => $request->ip(), 'user_agent' => substr((string) $request->userAgent(), 0, 255)];
            foreach ($offered as $purpose) {
                $grant = in_array($purpose, $chosen, true);
                $noticeId = $noticeIds[$purpose] ?? null;
                // The same answer again adds nothing to the proof: don't store it (a banner can be
                // posted over and over). A grant under a newer notice is new, so it is kept.
                $last = $this->consents->history($principal, $purpose, 1)->first();
                $same = $grant
                    ? $last?->action === Consent::GRANT && ($noticeId === null || $last->notice_id === $noticeId)
                    : in_array($last?->action, [Consent::DENY, Consent::WITHDRAW], true);
                if ($same) {
                    continue;
                }
                // No check against the purposes the screens offer: apps call this from their own
                // forms (sign-up) with their own purposes; check() above has validated each one.
                $grant
                    ? $this->consents->grant($principal, $purpose, $options + array_filter(['notice_id' => $noticeId]))
                    : $this->consents->deny($principal, $purpose, $options);
            }
        });
    }

    public function openRequest(Eloquent|PrincipalRef|array $principal, string $type, array $details = []): DataRequest
    {
        abort_unless(in_array($type, $this->requestTypes(), true), 422, 'This request type is not offered.');

        return $this->requests->open($principal, $type, (string) $this->config->get('sahmati.ui.identity_method', 'session'), $details);
    }

    /** @return Collection<int, DataRequest> newest first; at most $limit */
    public function requestsFor(Eloquent|PrincipalRef|array $principal, ?int $limit = null): Collection
    {
        return DataRequest::query()->where(PrincipalRef::from($principal)->columns())->latest()->orderByDesc('id')
            ->when($limit !== null, fn ($q) => $q->limit($limit))->get();
    }

    /** The person's own request, or 404 (never someone else's). */
    public function ownRequest(Eloquent|PrincipalRef|array $principal, string $id): DataRequest
    {
        return DataRequest::query()->where(PrincipalRef::from($principal)->columns())->findOrFail($id);
    }

    public function requestSummary(DataRequest $r): array
    {
        return [
            'id' => $r->id,
            'type' => $r->type,
            'status' => $r->status,
            'created_at' => $r->created_at?->toIso8601ZuluString(),
            'due_at' => $r->due_at->toIso8601ZuluString(),
            'completed_at' => $r->completed_at?->toIso8601ZuluString(),
            'rejected_reason' => $r->rejected_reason,
            'downloadable' => $r->exportAvailable(),
        ];
    }
}
