<?php

// Scale check for review 1.5: the retention run and has() must stay bounded in queries
// and memory as the number of people grows. Slow, so excluded by default
// (phpunit.xml); CI runs it with `vendor/bin/pest --group=slow`.
// SAHMATI_SCALE sets the number of people (default 100000, the review's figure).

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Sahmati\Laravel\Facades\Sahmati;
use Sahmati\Laravel\Support\PrincipalRef;

it('runs retention and has() in bounded queries and memory for many people', function () {
    $people = (int) (getenv('SAHMATI_SCALE') ?: 100000);
    config()->set('sahmati.retention.inactivity.enabled', true);
    config()->set('sahmati.retention.rules_commencement', '2027-05-13');
    Carbon::setTestNow('2031-01-01 00:00:00');
    $notice = Sahmati::notices()->publish(['marketing', 'ads_tracking']);

    // Everyone was active recently and withdrew marketing consent long ago, except
    // $due people, who went inactive. Seeded with bulk inserts.
    $due = 50;
    $old = now()->subYears(4)->format('Y-m-d H:i:s');
    $recent = now()->subDay()->format('Y-m-d H:i:s');
    $stamp = now()->format('Y-m-d H:i:s');
    DB::transaction(function () use ($people, $due, $old, $recent, $stamp, $notice) {
        foreach (array_chunk(range(1, $people), 500) as $ids) {
            $states = $consents = [];
            foreach ($ids as $id) {
                $states[] = ['id' => (string) Str::ulid(), 'principal_type' => 'user', 'principal_id' => (string) $id, 'is_child' => false,
                    'last_activity_at' => $id <= $due ? $old : $recent, 'created_at' => $stamp, 'updated_at' => $stamp];
                foreach (['grant', 'withdraw'] as $i => $action) {
                    $consents[] = ['id' => (string) Str::ulid(), 'principal_type' => 'user', 'principal_id' => (string) $id, 'purpose_key' => 'marketing',
                        'notice_id' => $notice->id, 'action' => $action, 'actor' => 'self', 'source' => 'web',
                        'at' => Carbon::parse($old)->addMinutes($i)->format('Y-m-d H:i:s'), 'created_at' => $stamp, 'updated_at' => $stamp];
                }
            }
            DB::table('sahmati_principal_states')->insert($states);
            DB::table('sahmati_consents')->insert($consents);
        }
    });
    $count = function (callable $fn): int {
        $n = 0;
        DB::listen(function () use (&$n) {
            $n++;
        });
        $fn();
        DB::getEventDispatcher()->forget(QueryExecuted::class);

        return $n;
    };

    gc_collect_cycles();
    $before = memory_get_usage();
    memory_reset_peak_usage();

    // First run: every withdrawal is due once; the $due inactive people are warned.
    $queries = $count(fn () => Sahmati::retention()->run());
    $firstPeak = memory_get_peak_usage() - $before;
    // Each reported withdrawal costs a marker insert; nothing else may grow with $people.
    expect($queries)->toBeLessThan($people * 2 + 500);

    // Second run: everything already handled. The cost must no longer depend on $people.
    $queries = $count(fn () => Sahmati::retention()->run());
    expect($queries)->toBeLessThan(50);
    expect($firstPeak)->toBeLessThan(64 * 1024 * 1024);   // streamed in chunks, never the whole table

    // has(): three purposes for one person cost at most three queries, then none.
    $ref = new PrincipalRef('user', (string) $people);
    $queries = $count(fn () => Sahmati::consents()->has($ref, 'marketing') || Sahmati::consents()->has($ref, 'ads_tracking') || Sahmati::consents()->has($ref, 'account') || true);
    expect($queries)->toBeLessThanOrEqual(3)
        ->and($count(fn () => Sahmati::consents()->has($ref, 'marketing')))->toBe(0);
})->group('slow');
