<?php

namespace Sahmati\Laravel\Retention;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Sahmati\Laravel\Consent\ConsentMemo;
use Sahmati\Laravel\Events\InactivityNotice;
use Sahmati\Laravel\Events\PrincipalErased;
use Sahmati\Laravel\Events\RetentionDue;
use Sahmati\Laravel\Exceptions\SahmatiException;
use Sahmati\Laravel\Holds\HoldManager;
use Sahmati\Laravel\Models\Consent;
use Sahmati\Laravel\Models\DataRequest;
use Sahmati\Laravel\Models\Hold;
use Sahmati\Laravel\Models\Marker;
use Sahmati\Laravel\Models\PrincipalState;
use Sahmati\Laravel\Models\ProcessingLog;
use Sahmati\Laravel\Models\ProcessorNotification;
use Sahmati\Laravel\Models\SharingLog;
use Sahmati\Laravel\PersonalData\PersonalDataRegistry;
use Sahmati\Laravel\Principals\PrincipalManager;
use Sahmati\Laravel\Processors\ProcessorNotifier;
use Sahmati\Laravel\Purposes\PurposeRegistry;
use Sahmati\Laravel\Requests\RequestManager;
use Sahmati\Laravel\Support\PrincipalRef;
use Throwable;

/**
 * Daily retention job (spec H-3, H-4, H-5; s.8(7)–(8), Rule 8).
 * Schedule: $schedule->command('sahmati:retention')->daily();
 */
class RetentionManager
{
    private const RELEASE_MARKER = 'retention.released_until';

    public function __construct(
        private Config $config,
        private Dispatcher $events,
        private HoldManager $holds,
        private PersonalDataRegistry $personalData,
        private PurposeRegistry $purposes,
    ) {}

    /** @return array{erased: int, retention_due: int, inactivity_notices: int, inactivity_erased: int, exports_expired: int, pruned: int} */
    public function run(): array
    {
        // Each step on its own: one that fails is reported, and the others still run.
        return [
            'erased' => $this->step(fn () => $this->eraseReleased()),
            'retention_due' => $this->step(fn () => $this->purposeRetention()),
            'inactivity_notices' => $this->step(fn () => $this->inactivityNotices()),
            'inactivity_erased' => $this->step(fn () => $this->inactivityErasure()),
            'exports_expired' => $this->step(fn () => app(RequestManager::class)->expireExports()),
            'pruned' => $this->step(fn () => $this->prune()),
        ];
    }

    /** @param  callable(): int  $step */
    private function step(callable $step): int
    {
        try {
            return $step();
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * Delete Sahmati's own records older than retention.prune_after_days (off by default; review
     * 2.5): processing and sharing logs, closed requests other than erasures (this job reads
     * those), sent or failed processor notifications, and holds that ended. Consents, notices,
     * markers and erasure records are kept: they are proof, or guard one-time actions.
     */
    public function prune(): int
    {
        $days = $this->config->get('sahmati.retention.prune_after_days');
        if ($days === null) {
            return 0;
        }
        $cutoff = now()->subDays(max((int) $days, (int) $this->config->get('sahmati.retention.log_hold_days', 365)));
        $batches = [
            ProcessingLog::query()->where('at', '<', $cutoff),
            SharingLog::query()->where('at', '<', $cutoff),
            DataRequest::query()->whereIn('status', ['completed', 'rejected'])->where('type', '!=', 'erasure')->where('updated_at', '<', $cutoff),
            ProcessorNotification::query()->whereIn('status', ['delivered', 'failed'])->where('updated_at', '<', $cutoff),
            Hold::query()->whereNotNull('until')->where('until', '<', $cutoff),
        ];
        $count = 0;
        foreach ($batches as $query) {
            // Select a batch of ids, then delete them: MySQL allows no LIMIT in a DELETE subquery.
            do {
                $ids = (clone $query)->limit(500)->pluck('id')->all();
                if ($ids !== []) {
                    $count += $query->getModel()->newQuery()->whereKey($ids)->delete();
                }
            } while (count($ids) === 500);
        }

        return $count;
    }

    /**
     * H-3: for people who asked for erasure, erase items whose holds have ended.
     * When no hold is left, mark them anonymised.
     */
    public function eraseReleased(): int
    {
        $count = 0;
        $failed = false;
        $now = now();
        $since = Marker::query()->where('key', self::RELEASE_MARKER)->value('at');
        // Only people with something to do: no active hold left, or a hold that ended since the
        // last complete run. Everyone else waits for their holds and is not loaded every day.
        $holds = (new Hold)->getTable();
        $states = (new PrincipalState)->getTable();
        $hold = fn ($q) => $q->select(DB::raw(1))->from($holds)
            ->whereColumn("{$holds}.principal_type", "{$states}.principal_type")
            ->whereColumn("{$holds}.principal_id", "{$states}.principal_id");
        $pending = PrincipalState::query()->whereNotNull('restricted_at')->whereNull('anonymised_at')
            ->where(fn ($q) => $q
                ->whereNotExists(fn ($h) => $hold($h)->where(fn ($w) => $w->whereNull("{$holds}.until")->orWhere("{$holds}.until", '>', $now)))
                ->orWhereExists(fn ($h) => $hold($h)->where("{$holds}.until", '<=', $now)
                    ->when($since !== null, fn ($w) => $w->where("{$holds}.until", '>', $since))))
            ->lazyById(500);

        foreach ($pending as $state) {
            $ref = new PrincipalRef($state->principal_type, $state->principal_id);

            // Only after an erasure was actually carried out (a completed request,
            // or the inactivity rule). Wait while a request is still open.
            $requests = DataRequest::query()->where($ref->columns())->where('type', 'erasure');
            $open = (clone $requests)->whereNotIn('status', ['completed', 'rejected'])->exists();
            $completed = (clone $requests)->where('status', 'completed')->exists();
            if ($open || (! $completed && $state->inactivity_erased_at === null)) {
                continue;
            }

            // Erase-once (H-6): only resources whose hold has ended since and that weren't erased yet.
            try {
                $erased = $this->personalData->erase($ref, $state->erasure_generation);
            } catch (Throwable $e) {
                report($e);   // one failing source must not stop the job for everyone; retried next run
                $failed = true;   // the window is not moved on, so the next run tries again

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
        if (! $failed) {
            Marker::query()->upsert([[
                'id' => (string) Str::ulid(), 'key' => self::RELEASE_MARKER, 'at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]], ['key'], ['at', 'updated_at']);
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

            // Only withdrawals that are still the person's latest record for the purpose and
            // haven't been reported yet, found in SQL, so handled ones aren't rescanned daily.
            $consents = (new Consent)->getTable();
            $markers = (new Marker)->getTable();
            /** @var Connection $connection */
            $connection = Consent::query()->getConnection();
            $grammar = $connection->getQueryGrammar();
            $consentId = $grammar->wrap("{$consents}.id");
            $markerKey = match ($connection->getDriverName()) {
                'mysql', 'mariadb' => "concat('retention.due:', {$consentId})",
                'sqlsrv' => "('retention.due:' + cast({$consentId} as nvarchar(64)))",
                default => "('retention.due:' || {$consentId})",
            };

            $seq = fn (string $table) => 'coalesce('.$grammar->wrap("{$table}.seq").', 0)';
            $col = fn (string $table, string $column) => $grammar->wrap("{$table}.{$column}");
            $laterThan = "({$seq('later')} > {$seq($consents)} or ({$seq('later')} = {$seq($consents)} and ("
                ."{$col('later', 'at')} > {$col($consents, 'at')} or ({$col('later', 'at')} = {$col($consents, 'at')} and {$col('later', 'id')} > {$col($consents, 'id')}))))";

            $withdrawals = Consent::query()
                ->where('purpose_key', $key)
                ->where('action', Consent::WITHDRAW)
                ->where('at', '<=', now()->subDays($days))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from("{$consents} as later")
                    ->whereColumn('later.principal_type', "{$consents}.principal_type")
                    ->whereColumn('later.principal_id', "{$consents}.principal_id")
                    ->whereColumn('later.purpose_key', "{$consents}.purpose_key")
                    // Only a new grant cancels the withdrawal (a deny doesn't), and "later" is
                    // ledger order (C-3): seq, then at, then id. Ids and times come from each
                    // server's clock, so they alone can't order records.
                    ->where('later.action', Consent::GRANT)
                    ->whereRaw($laterThan))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from($markers)->whereRaw($grammar->wrap("{$markers}.key")." = {$markerKey}"))
                ->lazyById(500);

            foreach ($withdrawals as $record) {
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

        $candidates = $this->inactiveCandidates(now()->addHours($noticeHours), fn ($q) => $q->whereNull('notified_inactivity_at')->whereNull('restricted_at'));
        foreach ($candidates as [$state, $eraseAt]) {
            if ($state->notified_inactivity_at === null && now()->gte($eraseAt->subHours($noticeHours))) {
                // Claimed with a conditional update, so two servers never both send the notice.
                $won = PrincipalState::query()->whereKey($state->getKey())->whereNull('notified_inactivity_at')
                    ->update(['notified_inactivity_at' => now(), 'updated_at' => now()]);
                if ($won !== 1) {
                    continue;
                }
                try {
                    $this->events->dispatch(new InactivityNotice(new PrincipalRef($state->principal_type, $state->principal_id), $eraseAt));
                } catch (Throwable $e) {
                    // The warning didn't go out (mail down?): undo the claim, so the person is
                    // never erased without one (Rule 8(2)). The next run tries again.
                    PrincipalState::query()->whereKey($state->getKey())->update(['notified_inactivity_at' => null]);
                    report($e);

                    continue;
                }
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

        $candidates = $this->inactiveCandidates(now(), fn ($q) => $q->whereNotNull('notified_inactivity_at')->whereNull('restricted_at'));
        foreach ($candidates as [$state, $eraseAt]) {
            if ($state->notified_inactivity_at === null || $state->restricted_at !== null) {
                continue;
            }
            // At least $noticeHours must pass after the warning, even if it went out late (Rule 8(2)).
            $earliest = CarbonImmutable::instance($state->notified_inactivity_at)->addHours($noticeHours);
            if (now()->gte($eraseAt) && now()->gte($earliest)) {
                $ref = new PrincipalRef($state->principal_type, $state->principal_id);
                if (! $this->personalData->canErase($ref)) {
                    report(SahmatiException::make(SahmatiException::NO_ERASURE_SOURCE,
                        "Inactivity erasure skipped: no registered personal data source can erase data of principal type '{$ref->type}'."));

                    continue;
                }
                // Claim the person first, so two servers never both erase and emit. The claim is
                // the explicit inactivity marker (H-3 erases held items later, even after new
                // activity) and starts a new erasure generation (H-6). It fails if they came back.
                // The processor notifications are saved with the claim (PN-4); identifiers are
                // captured first, while the data still exists.
                $notifier = app(ProcessorNotifier::class);
                $notifier->capture($ref);
                $won = DB::transaction(function () use ($state, $ref, $notifier) {
                    $won = PrincipalState::query()->whereKey($state->getKey())
                        ->whereNull('restricted_at')->whereNull('anonymised_at')
                        ->where('notified_inactivity_at', $state->notified_inactivity_at)
                        ->where('last_activity_at', $state->last_activity_at)
                        ->increment('erasure_generation', 1, ['restricted_at' => now(), 'inactivity_erased_at' => now(), 'updated_at' => now()]);
                    if ($won === 1) {
                        $notifier->queue($ref, $this->allProcessors(), 'principal.erased', ['instruction' => 'erase']);
                    }

                    return $won;
                });
                if ($won !== 1) {
                    continue;
                }
                $state->refresh();
                ConsentMemo::forgetFor($state);
                $complete = true;
                try {
                    $erased = $this->personalData->erase($ref, $state->erasure_generation);
                } catch (Throwable $e) {
                    report($e);   // what's left is erased by eraseReleased() on a later run
                    $erased = [];
                    $complete = false;
                }
                app(PrincipalManager::class)->scrub($ref);   // H-7
                // Processors are told even if one of our own sources failed: their copy is separate.
                $this->events->dispatch(new PrincipalErased($ref, $erased, $this->allProcessors()));
                // Not anonymised while a source failed: eraseReleased() must still pick them up.
                if ($complete && $this->holds->active($ref)->isEmpty()) {
                    $state->update(['anonymised_at' => now()]);
                }
                $count++;
            }
        }

        return $count;
    }

    /**
     * People whose inactivity deadline falls on or before $by, streamed in id order.
     * deadline = max(last_activity_at, rules commencement) + period, so the cut-off
     * is a plain last_activity_at <= $by - period filter in SQL.
     *
     * @param  callable(Builder<PrincipalState>): mixed  $filter
     * @return iterable<array{0: PrincipalState, 1: CarbonImmutable}>
     */
    private function inactiveCandidates(\DateTimeInterface $by, callable $filter): iterable
    {
        $period = (int) $this->config->get('sahmati.retention.inactivity.period_days', 1095);
        $floor = CarbonImmutable::parse($this->config->get('sahmati.retention.rules_commencement', '2027-05-13'));
        $cutoff = CarbonImmutable::instance($by)->subDays($period);
        if ($floor->gt($cutoff)) {
            return;   // nobody's deadline can be before commencement + period
        }

        $query = PrincipalState::query()
            ->whereNotNull('last_activity_at')
            ->where('last_activity_at', '<=', $cutoff)
            ->whereNull('anonymised_at');
        $filter($query);

        foreach ($query->lazyById(500) as $s) {
            $start = CarbonImmutable::instance($s->last_activity_at);
            $start = $start->lt($floor) ? $floor : $start;

            yield [$s, $start->addDays($period)];
        }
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
