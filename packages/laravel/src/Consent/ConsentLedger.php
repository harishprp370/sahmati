<?php

namespace Sahmati\Laravel\Consent;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Sahmati\Laravel\Events\ConsentDenied;
use Sahmati\Laravel\Events\ConsentGranted;
use Sahmati\Laravel\Events\ConsentWithdrawn;
use Sahmati\Laravel\Exceptions\SahmatiException;
use Sahmati\Laravel\Holds\HoldManager;
use Sahmati\Laravel\Models\Consent;
use Sahmati\Laravel\Models\Notice;
use Sahmati\Laravel\Notices\NoticeManager;
use Sahmati\Laravel\Principals\PrincipalManager;
use Sahmati\Laravel\Processors\ProcessorNotifier;
use Sahmati\Laravel\Purposes\PurposeRegistry;
use Sahmati\Laravel\Support\PrincipalRef;
use Throwable;

/**
 * Append-only consent ledger (spec rules C-1 … C-9, G-3).
 */
class ConsentLedger
{
    public const GRANTED = 'granted';

    public const DENIED = 'denied';

    public const WITHDRAWN = 'withdrawn';

    public const NONE = 'none';

    public function __construct(
        private PurposeRegistry $purposes,
        private NoticeManager $notices,
        private PrincipalManager $principals,
        private Dispatcher $events,
        private Config $config,
        private Cache $cache,
        private HoldManager $holds,
    ) {}

    /**
     * Record consent (C-1, C-2, C-6, C-7, C-8).
     *
     * @param  array{actor?: string, actor_ref?: string, notice_id?: string, source?: string, ip?: string, user_agent?: string}  $options
     */
    public function grant(Eloquent|PrincipalRef|array $principal, string $purpose, array $options = []): Consent
    {
        $ref = PrincipalRef::from($principal);
        $this->check($ref, $purpose, Consent::GRANT, $options);
        $record = $this->append($ref, $purpose, Consent::GRANT, $options);
        $this->events->dispatch(new ConsentGranted($ref, $record));

        return $record;
    }

    /**
     * The checks a grant or deny makes before writing (C-2, C-6, C-7, C-8), without writing
     * anything: lets a whole set of choices be checked before any is saved.
     */
    public function check(Eloquent|PrincipalRef|array $principal, string $purpose, string $action, array $options = []): void
    {
        $ref = PrincipalRef::from($principal);
        $this->assertConsentBased($purpose);
        $this->resolveNotice($purpose, $action === Consent::GRANT ? ($options['notice_id'] ?? null) : null);
        if ($action !== Consent::GRANT) {
            return;
        }

        if ($this->principals->isChild($ref)) {
            if ($this->purposes->blockedForChildren($purpose)) {
                throw SahmatiException::make(SahmatiException::CHILD_BLOCKED_PURPOSE,
                    "Purpose '{$purpose}' (tracking, monitoring or targeted ads) is not allowed for children (s.9(3)).");
            }
            $exempt = $this->purposes->isChildExempt($purpose);
            $guardianOk = ($options['actor'] ?? 'self') === 'guardian'
                && $this->principals->verifiedGuardian($ref, $options['actor_ref'] ?? null) !== null;
            if (! $exempt && ! $guardianOk) {
                throw SahmatiException::make(SahmatiException::CHILD_NEEDS_GUARDIAN,
                    'Consent for a child must come from a verified parent or guardian (s.9(1), Rule 10).');
            }
        }
    }

    /** Record that consent was refused. */
    public function deny(Eloquent|PrincipalRef|array $principal, string $purpose, array $options = []): Consent
    {
        $ref = PrincipalRef::from($principal);
        $this->assertConsentBased($purpose);

        // C-10: saying no after saying yes is a withdrawal, so processors are told (s.6(6)).
        if ($this->latest($ref, $purpose)?->action === Consent::GRANT
            && ($withdrawn = $this->withdraw($ref, $purpose, $options)) !== null) {
            return $withdrawn;
        }

        $record = $this->append($ref, $purpose, Consent::DENY, $options);
        $this->events->dispatch(new ConsentDenied($ref, $record));

        return $record;
    }

    /** Withdraw consent (C-5, C-9). Returns null when nothing was granted. */
    public function withdraw(Eloquent|PrincipalRef|array $principal, string $purpose, array $options = []): ?Consent
    {
        $ref = PrincipalRef::from($principal);
        $processors = $this->purposes->processorsFor($purpose);
        $notifier = app(ProcessorNotifier::class);
        $captured = false;
        for ($attempt = 0; ; $attempt++) {
            $latest = $this->latest($ref, $purpose);
            if ($latest?->action !== Consent::GRANT) {
                return null;
            }
            if (! $captured) {
                $notifier->capture($ref);   // identifiers first, while the data exists
                $captured = true;
            }

            // The withdrawal and its processor notifications are saved together (PN-4), so a crash
            // after commit cannot lose the s.6(6) instruction. The withdrawal takes the seq after
            // the grant it withdraws: of two withdrawals at once, one is saved and the other finds
            // the purpose already withdrawn.
            try {
                $record = DB::transaction(function () use ($ref, $purpose, $options, $latest, $processors, $notifier) {
                    $record = $this->append($ref, $purpose, Consent::WITHDRAW, $options + ['notice_id' => $latest->notice_id], $latest);
                    $notifier->queue($ref, $processors, 'consent.withdrawn', ['purpose' => $purpose, 'instruction' => 'stop_processing']);

                    return $record;
                });
                break;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 4) {
                    throw $e;
                }
                app(ConsentMemo::class)->forget($ref);
            }
        }
        $this->events->dispatch(new ConsentWithdrawn($ref, $record, $processors));

        return $record;
    }

    /** granted | denied | withdrawn | none (C-3). */
    public function state(Eloquent|PrincipalRef|array $principal, string $purpose): string
    {
        return match ($this->latest(PrincipalRef::from($principal), $purpose)?->action) {
            Consent::GRANT => self::GRANTED,
            Consent::DENY => self::DENIED,
            Consent::WITHDRAW => self::WITHDRAWN,
            default => self::NONE,
        };
    }

    /** May this purpose be used for this person right now? (C-4, C-8, R-2, G-3) */
    public function has(Eloquent|PrincipalRef|array $principal, string $purpose): bool
    {
        $ref = PrincipalRef::from($principal);
        if (! $this->purposes->exists($purpose)) {
            return false;   // unknown purpose: deny rather than error
        }
        $memo = app(ConsentMemo::class);
        if (($memoised = $memo->get($ref, $purpose)) !== null) {
            return $memoised;
        }
        $definition = $this->purposes->get($purpose);
        $cacheKey = "sahmati:has:{$ref->type}:{$ref->id}:{$purpose}";

        try {
            $result = $this->evaluate($ref, $purpose, $definition);
        } catch (Throwable $e) {
            report($e);   // never silent: a database outage must show up (review 2.11)

            return match ($this->config->get('sahmati.consent.on_failure', 'closed')) {
                'open' => true,
                'cache' => (bool) $this->cache->get($cacheKey, false),
                default => false,
            };
        }

        if ($this->config->get('sahmati.consent.on_failure') === 'cache') {
            $this->cache->put($cacheKey, $result, (int) $this->config->get('sahmati.consent.cache_ttl_seconds', 60));
        }
        $memo->put($ref, $purpose, $result);   // failures above are not memoised

        return $result;
    }

    /** All records for one person, oldest first (proof under s.6(10)). */
    /** @return Collection<int, Consent> */
    public function history(Eloquent|PrincipalRef|array $principal, ?string $purpose = null, ?int $limit = null): Collection
    {
        $query = Consent::query()
            ->where(PrincipalRef::from($principal)->columns())
            ->when($purpose, fn ($q) => $q->where('purpose_key', $purpose));
        if ($limit !== null) {   // the newest $limit, still oldest first
            return $query->orderByDesc('at')->orderByRaw('coalesce(seq, 0) desc')->orderByDesc('id')->limit($limit)->get()->reverse()->values();
        }

        return $query->orderBy('at')->orderByRaw('coalesce(seq, 0)')->orderBy('id')->get();
    }

    private function evaluate(PrincipalRef $ref, string $purpose, array $definition): bool
    {
        $state = app(ConsentMemo::class)->state($ref, fn () => $this->principals->state($ref));

        if ($state?->restricted_at !== null && ! $this->holds->coversPurpose($ref, $purpose)) {
            return false;   // R-2: only purposes kept under a hold continue
        }
        if ($state?->is_child && $this->purposes->blockedForChildren($purpose)) {
            return false;   // C-8
        }
        if ($definition['basis'] === 'legitimate_use') {
            return true;    // C-4
        }

        return $this->latest($ref, $purpose)?->action === Consent::GRANT;
    }

    private function latest(PrincipalRef $ref, string $purpose): ?Consent
    {
        return Consent::query()
            ->where($ref->columns())
            ->where('purpose_key', $purpose)
            ->orderByRaw('coalesce(seq, 0) desc')->orderByDesc('at')->orderByDesc('id')
            ->first();
    }

    /** The notice a record cites (C-2): the one given, if published and covering the purpose, else the current one. */
    private function resolveNotice(string $purpose, ?string $noticeId): Notice
    {
        $notice = $noticeId !== null ? $this->notices->find($noticeId) : $this->notices->current($purpose);
        if ($notice === null || ! $notice->covers($purpose)) {
            throw SahmatiException::make(SahmatiException::NO_PUBLISHED_NOTICE,
                "No published notice covers purpose '{$purpose}'. Publish one first (C-2, s.5).");
        }

        return $notice;
    }

    private function assertConsentBased(string $purpose): void
    {
        if (! $this->purposes->isConsentBased($purpose)) {
            throw SahmatiException::make(SahmatiException::NOT_CONSENT_BASED,
                "Purpose '{$purpose}' uses a legitimate use (s.7), so there is no consent to record (C-6).");
        }
    }

    private function append(PrincipalRef $ref, string $purpose, string $action, array $options, ?Consent $after = null): Consent
    {
        $notice = $this->resolveNotice($purpose, $options['notice_id'] ?? null);

        // Each record takes the next seq after the latest one (unique per person and purpose):
        // records are ordered by it, not by the server clock (C-3), and two writes at once can't
        // both follow the same record. With $after given (withdraw), a conflict is the caller's to
        // handle; otherwise read the latest again and retry.
        for ($attempt = 0; ; $attempt++) {
            $latest = $after ?? $this->latest($ref, $purpose);
            try {
                return DB::transaction(fn () => Consent::query()->create($ref->columns() + [
                    'purpose_key' => $purpose,
                    'notice_id' => $notice->id,
                    'action' => $action,
                    'actor' => $options['actor'] ?? 'self',
                    'actor_ref' => $options['actor_ref'] ?? null,
                    'source' => $options['source'] ?? 'web',
                    'ip' => $options['ip'] ?? null,
                    'user_agent' => $options['user_agent'] ?? null,
                    'at' => now(),
                    'seq' => ((int) $latest?->seq) + 1,
                ]));
            } catch (UniqueConstraintViolationException $e) {
                if ($after !== null || $attempt >= 4) {
                    throw $e;
                }
            }
        }
    }
}
