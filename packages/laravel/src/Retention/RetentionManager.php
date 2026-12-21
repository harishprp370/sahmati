<?php

namespace Sahmati\Laravel\Retention;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Sahmati\Laravel\Events\InactivityNotice;
use Sahmati\Laravel\Events\PrincipalErased;
use Sahmati\Laravel\Events\RetentionDue;
use Sahmati\Laravel\Holds\HoldManager;
use Sahmati\Laravel\Models\Consent;
use Sahmati\Laravel\Models\Marker;
use Sahmati\Laravel\Models\PrincipalState;
use Sahmati\Laravel\PersonalData\PersonalDataRegistry;
use Sahmati\Laravel\Purposes\PurposeRegistry;
use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Daily retention job (spec H-3, H-4, H-5; s.8(7)–(8), Rule 8).
 * Schedule: $schedule->command('sahmati:retention')->daily();
 */
class RetentionManager
{
    public function __construct(
        private Config $config,
        private Dispatcher $events,
        private HoldManager $holds,
        private PersonalDataRegistry $personalData,
        private PurposeRegistry $purposes,
    ) {}

    /** @return array{erased: int, retention_due: int, inactivity_notices: int, inactivity_erased: int} */
    public function run(): array
    {
        return [
            'erased' => $this->eraseReleased(),
            'retention_due' => $this->purposeRetention(),
            'inactivity_notices' => $this->inactivityNotices(),
            'inactivity_erased' => $this->inactivityErasure(),
        ];
    }

    /**
     * H-3: for people who asked for erasure, erase items whose holds have ended.
     * When no hold is left, mark them anonymised.
     */
    public function eraseReleased(): int
    {
        $count = 0;
        $pending = PrincipalState::query()->whereNotNull('restricted_at')->whereNull('anonymised_at')->get();

        foreach ($pending as $state) {
            $ref = new PrincipalRef($state->principal_type, $state->principal_id);

            // Only after an erasure was actually carried out (a completed request,
            // or the inactivity rule). Wait while a request is still open.
            $requests = \Sahmati\Laravel\Models\DataRequest::query()->where($ref->columns())->where('type', 'erasure');
            $open = (clone $requests)->whereNotIn('status', ['completed', 'rejected'])->exists();
            $completed = (clone $requests)->where('status', 'completed')->exists();
            if ($open || (! $completed && $state->notified_inactivity_at === null)) {
                continue;
            }

            // Erase-once (H-6): only resources whose hold has ended since and that weren't erased yet.
            try {
                $erased = $this->personalData->erase($ref);
            } catch (\Throwable $e) {
                report($e);   // one failing source must not stop the job for everyone; retried next run
                continue;
            }

            if ($erased !== []) {
                // Processors were told at the first erasure; this only reports newly released items.
                $this->events->dispatch(new PrincipalErased($ref, $erased, []));
                $count++;
            }
            if ($this->holds->active($ref)->isEmpty()) {
                $state->update(['anonymised_at' => now()]);
            }
        }

        return $count;
    }

    /**
     * H-4: when consent for a purpose was withdrawn and its retention period has passed,
     * tell the app (once) so it can erase data used only for that purpose.
     */
    public function purposeRetention(): int
    {
        $count = 0;

        foreach ($this->purposes->all() as $key => $purpose) {
            if (($purpose['basis'] ?? null) !== 'consent') {
                continue;
            }
            $days = (int) ($purpose['retention_days'] ?? 0);

            $withdrawals = Consent::query()
                ->where('purpose_key', $key)
                ->where('action', Consent::WITHDRAW)
                ->where('at', '<=', now()->subDays($days))
                ->get();

            foreach ($withdrawals as $record) {
                $latest = Consent::query()->where($record->only(['principal_type', 'principal_id']))
                    ->where('purpose_key', $key)->orderByDesc('at')->orderByDesc('id')->first();
                if ($latest?->id !== $record->id) {
                    continue;   // granted again since
                }

                $ref = new PrincipalRef($record->principal_type, $record->principal_id);
                Marker::once("retention.due:{$record->id}", function () use ($ref, $key, $record, &$count) {
                    $this->events->dispatch(new RetentionDue($ref, $key, $record->id));
                    $count++;
                });
            }
        }

        return $count;
    }

    /** H-5 (part 1): warn people before inactivity erasure (Rule 8(2)). */
    public function inactivityNotices(): int
    {
        if (! $this->inactivityEnabled()) {
            return 0;
        }
        $count = 0;
        $noticeHours = max(48, (int) $this->config->get('sahmati.retention.inactivity.notice_hours', 48));

        foreach ($this->inactiveCandidates() as [$state, $eraseAt]) {
            if ($state->notified_inactivity_at === null && now()->gte($eraseAt->subHours($noticeHours))) {
                $state->update(['notified_inactivity_at' => now()]);
                $this->events->dispatch(new InactivityNotice(new PrincipalRef($state->principal_type, $state->principal_id), $eraseAt));
                $count++;
            }
        }

        return $count;
    }

    /** H-5 (part 2): erase after the period if the person was warned and stayed inactive. */
    public function inactivityErasure(): int
    {
        if (! $this->inactivityEnabled()) {
            return 0;
        }
        $count = 0;
        $noticeHours = max(48, (int) $this->config->get('sahmati.retention.inactivity.notice_hours', 48));

        foreach ($this->inactiveCandidates() as [$state, $eraseAt]) {
            if ($state->notified_inactivity_at === null || $state->restricted_at !== null) {
                continue;
            }
            // At least $noticeHours must pass after the warning, even if it went out late (Rule 8(2)).
            $earliest = CarbonImmutable::instance($state->notified_inactivity_at)->addHours($noticeHours);
            if (now()->gte($eraseAt) && now()->gte($earliest)) {
                $ref = new PrincipalRef($state->principal_type, $state->principal_id);
                $state->update(['restricted_at' => now()]);
                app(\Sahmati\Laravel\Processors\ProcessorNotifier::class)->capture($ref);   // before the data is gone
                try {
                    $erased = $this->personalData->erase($ref);
                } catch (\Throwable $e) {
                    report($e);   // what's left is erased by eraseReleased() on a later run
                    $erased = [];
                }
                // Processors are told even if one of our own sources failed: their copy is separate.
                $this->events->dispatch(new PrincipalErased($ref, $erased, $this->allProcessors()));
                if ($this->holds->active($ref)->isEmpty()) {
                    $state->update(['anonymised_at' => now()]);
                }
                $count++;
            }
        }

        return $count;
    }

    /** @return list<array{0: PrincipalState, 1: CarbonImmutable}> */
    private function inactiveCandidates(): array
    {
        $period = (int) $this->config->get('sahmati.retention.inactivity.period_days', 1095);
        $floor = CarbonImmutable::parse($this->config->get('sahmati.retention.rules_commencement', '2027-05-13'));

        return PrincipalState::query()
            ->whereNotNull('last_activity_at')
            ->whereNull('anonymised_at')
            ->get()
            ->map(function (PrincipalState $s) use ($period, $floor) {
                $start = CarbonImmutable::instance($s->last_activity_at);
                $start = $start->lt($floor) ? $floor : $start;

                return [$s, $start->addDays($period)];
            })
            ->all();
    }

    private function inactivityEnabled(): bool
    {
        return (bool) $this->config->get('sahmati.retention.inactivity.enabled', false);
    }

    /** @return list<string> */
    private function allProcessors(): array
    {
        return array_map('strval', array_keys($this->config->get('sahmati.processors', [])));
    }
}
