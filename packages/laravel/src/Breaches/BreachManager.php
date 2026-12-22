<?php

namespace Sahmati\Laravel\Breaches;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Sahmati\Laravel\Events\BreachRecorded;
use Sahmati\Laravel\Events\BreachReportDueSoon;
use Sahmati\Laravel\Events\BreachReportOverdue;
use Sahmati\Laravel\Exceptions\SahmatiException;
use Sahmati\Laravel\Models\Breach;
use Sahmati\Laravel\Models\BreachNotification;
use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Breach register (s.8(6), Rule 7; spec rules B-1 … B-4).
 * Sahmati records and reminds; sending to the Board and to people is the app's job.
 */
class BreachManager
{
    /** Rule 7(1)(a)–(e): what each affected person must be told. */
    public const NOTICE_FIELDS = ['description', 'consequences', 'mitigation', 'safety_steps', 'contact'];

    public function __construct(private Config $config, private Dispatcher $events) {}

    /**
     * @param  array{aware_at?: mixed, kind?: string, description?: string, occurred_at?: mixed, location?: string, likely_impact?: string, data_items?: list<string>, affected_count?: int}  $fields
     */
    public function record(array $fields): Breach
    {
        if (! in_array($fields['kind'] ?? null, Breach::KINDS, true)) {
            throw new InvalidArgumentException('Breach kind must be one of: '.implode(', ', Breach::KINDS).' (s.2(u)).');
        }
        if (blank($fields['description'] ?? null)) {
            throw new InvalidArgumentException('A breach needs a description (Rule 7(2)(a)).');
        }

        $aware = CarbonImmutable::parse($fields['aware_at'] ?? now());

        $breach = Breach::query()->create(array_intersect_key($fields, array_flip([
            'occurred_at', 'kind', 'description', 'location', 'likely_impact', 'data_items', 'affected_count',
        ])) + [
            'aware_at' => $aware,
            'report_due_at' => $aware->addHours($this->reportHours()),   // B-1
            'status' => 'open',
        ]);

        $this->events->dispatch(new BreachRecorded($breach));

        return $breach;
    }

    /** The Board was told "without delay" (Rule 7(2)(a)). */
    public function markInitialNotice(Breach|string $breach, ?DateTimeInterface $at = null): Breach
    {
        return $this->transition($breach, ['open', 'reported'], ['initial_notice_at' => $at ?? now()]);
    }

    /** The Board allowed more time (Rule 7(2)(b)). */
    public function extend(Breach|string $breach, DateTimeInterface $until): Breach
    {
        $breach = $this->find($breach);
        if (CarbonImmutable::instance($until)->lte($breach->report_due_at)) {
            throw new InvalidArgumentException('An extension must move the deadline later.');
        }

        // New deadline: reminders fire again for it.
        return $this->transition($breach, ['open'], ['extension_until' => $until, 'report_due_at' => $until,
            'due_soon_notified_at' => null, 'overdue_notified_at' => null]);
    }

    /** Detailed report sent to the Board. */
    public function markReported(Breach|string $breach, array $details = [], ?DateTimeInterface $at = null): Breach
    {
        return $this->transition($breach, ['open', 'reported'],
            array_intersect_key($details, array_flip(['cause', 'mitigation', 'remediation', 'findings', 'likely_impact']))
            + ['reported_at' => $at ?? now(), 'status' => 'reported']);
    }

    /** Close a reported breach (B-5): an unreported one stays open so the overdue reminder still fires. */
    public function close(Breach|string $breach): Breach
    {
        return $this->transition($breach, ['reported'], ['status' => 'closed']);
    }

    public function find(Breach|string $breach): Breach
    {
        if ($breach instanceof Breach) {
            return $breach;
        }

        return Breach::query()->find($breach)
            ?? throw SahmatiException::make(SahmatiException::NOT_FOUND, "Breach {$breach} not found.");
    }

    /**
     * B-5: open → reported → closed. The update is conditional on the status, so two servers
     * can't both move the same breach.
     *
     * @param  list<string>  $from
     * @param  array<string, mixed>  $values
     */
    private function transition(Breach|string $breach, array $from, array $values): Breach
    {
        $breach = $this->find($breach);
        $breach->fill($values);
        $updated = Breach::query()->whereKey($breach->getKey())->whereIn('status', $from)
            ->update($breach->getDirty() + ['updated_at' => now()]);
        if ($updated !== 1) {
            $status = Breach::query()->whereKey($breach->getKey())->value('status');
            throw SahmatiException::make(SahmatiException::BREACH_STATE,
                "Breach {$breach->id} is {$status}; this needs it to be ".implode(' or ', $from).' (B-5).');
        }

        return $breach->refresh();
    }

    /**
     * Record a notice sent to an affected person (B-3). The app sends it; this checks
     * the content covers Rule 7(1)(a)–(e) and keeps the record for the Board report.
     *
     * @param  array{description: string, consequences: string, mitigation: string, safety_steps: string, contact?: string}  $content
     */
    public function notify(Breach $breach, Eloquent|PrincipalRef|array $principal, string $channel, array $content): BreachNotification
    {
        $content['contact'] ??= $this->config->get('sahmati.contact');
        $missing = array_filter(self::NOTICE_FIELDS, fn ($f) => blank($content[$f] ?? null));

        if ($missing !== []) {
            throw SahmatiException::make(SahmatiException::NOTIFICATION_INCOMPLETE,
                'Breach notice is missing: '.implode(', ', $missing).' (Rule 7(1)).');
        }

        return BreachNotification::query()->create(PrincipalRef::from($principal)->columns() + [
            'breach_id' => $breach->id,
            'channel' => $channel,
            'content' => $content,
            'sent_at' => now(),
        ]);
    }

    /** Draft of the detailed Board report, Rule 7(2)(b)(i)–(vi) (B-4). */
    public function reportDraft(Breach $breach): array
    {
        // Aggregates in the database: a breach can reach every user, so never load each row.
        $byChannel = $breach->notifications()->toBase()->selectRaw('channel, count(*) as n')->groupBy('channel')->pluck('n', 'channel')
            ->map(fn ($n) => (int) $n)->all();
        $span = $breach->notifications()->toBase()->selectRaw('min(sent_at) as first_at, max(sent_at) as last_at')->first();
        $at = fn ($v) => $v === null ? null : Carbon::parse($v, 'UTC')->toIso8601ZuluString();

        return [
            'breach_id' => $breach->id,
            'aware_at' => $breach->aware_at->toIso8601ZuluString(),
            'report_due_at' => $breach->report_due_at->toIso8601ZuluString(),
            'i_details' => [
                'kind' => $breach->kind,
                'description' => $breach->description,
                'occurred_at' => $breach->occurred_at?->toIso8601ZuluString(),
                'location' => $breach->location,
                'likely_impact' => $breach->likely_impact,
                'data_items' => $breach->data_items,
                'affected_count' => $breach->affected_count,
            ],
            'ii_facts_and_cause' => $breach->cause,
            'iii_mitigation' => $breach->mitigation,
            'iv_findings_about_who_caused_it' => $breach->findings,
            'v_remediation' => $breach->remediation,
            'vi_notifications' => [
                'count' => array_sum($byChannel),
                'by_channel' => $byChannel,
                'first_sent_at' => $at($span?->first_at),
                'last_sent_at' => $at($span?->last_at),
            ],
        ];
    }

    /**
     * Fire due-soon (24h before the deadline) and overdue events, once each (B-2).
     *
     * @return int events fired
     */
    public function checkDeadlines(): int
    {
        $fired = 0;
        $open = Breach::query()->whereNull('reported_at')->where('status', 'open')->get();

        foreach ($open as $breach) {
            if ($breach->due_soon_notified_at === null && now()->gte($breach->report_due_at->copy()->subHours(24)) && now()->lt($breach->report_due_at)) {
                if ($this->claim($breach, 'due_soon_notified_at')) {
                    $this->events->dispatch(new BreachReportDueSoon($breach));
                    $fired++;
                }
            }
            if ($breach->overdue_notified_at === null && now()->gt($breach->report_due_at)) {
                if ($this->claim($breach, 'overdue_notified_at')) {
                    $this->events->dispatch(new BreachReportOverdue($breach));
                    $fired++;
                }
            }
        }

        return $fired;
    }

    /** Set $column only if still empty; true if this run set it (safe across servers). */
    private function claim(Breach $breach, string $column): bool
    {
        $won = Breach::query()->whereKey($breach->getKey())->whereNull($column)->update([$column => now()]) === 1;
        if ($won) {
            $breach->setAttribute($column, now())->syncOriginalAttribute($column);
        }

        return $won;
    }

    private function reportHours(): int
    {
        return max(1, min(72, (int) $this->config->get('sahmati.breach.report_hours', 72)));
    }
}
