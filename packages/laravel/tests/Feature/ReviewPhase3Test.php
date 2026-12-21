<?php

// Fixes from the December 2026 review, phase 3 (1.5 and the indexes in section 3).

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Sahmati\Laravel\Events\RetentionDue;
use Sahmati\Laravel\Facades\Sahmati;
use Sahmati\Laravel\Models\Hold;
use Sahmati\Laravel\Support\PrincipalRef;

beforeEach(function () {
    Sahmati::notices()->publish(['marketing', 'ads_tracking']);
    $this->ref = new PrincipalRef('user', '1');
});

function countQueries(callable $fn): int
{
    $n = 0;
    DB::listen(function () use (&$n) {
        $n++;
    });
    $fn();

    return $n;
}

it('keeps one Rule 8(3) hold row per resource and extends only that one', function () {
    Sahmati::log($this->ref, 'read', 'account', 'orders/1');
    Carbon::setTestNow(now()->addMonth());
    Sahmati::log($this->ref, 'read', 'account', 'orders/2');
    Sahmati::log($this->ref, 'read', 'account', 'orders/2');

    $holds = Hold::query()->where('kind', 'rule_8_3')->orderBy('resource')->get();
    expect($holds)->toHaveCount(2)
        ->and($holds->pluck('resource')->all())->toBe(['orders/1', 'orders/2'])
        ->and($holds[0]->scope)->toBe(['orders/1'])
        ->and($holds[1]->until->gt($holds[0]->until))->toBeTrue();   // orders/1 is not kept longer than its own logs need
    expect(Sahmati::holds()->isHeld($this->ref, 'orders/1'))->toBeTrue()
        ->and(Sahmati::holds()->isHeld($this->ref, 'orders/3'))->toBeFalse();
});

it('migrates 0.1.0 JSON log holds into one row per resource', function () {
    $migration = require __DIR__.'/../../database/migrations/update_sahmati_tables_0_2.php.stub';
    $migration->down();
    DB::table('sahmati_holds')->insert([
        'id' => (string) Str::ulid(), 'principal_type' => 'user', 'principal_id' => '9', 'kind' => 'rule_8_3',
        'law_ref' => 'DPDP Rules 2025, rule 8(3)', 'scope' => json_encode(['a/1', 'a/2', 'a/3']),
        'until' => now()->addYear(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $migration->up();

    $rows = DB::table('sahmati_holds')->where('principal_id', '9')->orderBy('resource')->get();
    expect($rows->pluck('resource')->all())->toBe(['a/1', 'a/2', 'a/3'])
        ->and(json_decode($rows[2]->scope, true))->toBe(['a/3']);
    expect(Schema::hasIndex('sahmati_consents', ['principal_type', 'principal_id', 'purpose_key', 'at']))->toBeTrue()
        ->and(Schema::hasIndex('sahmati_data_requests', ['status', 'due_at']))->toBeTrue();
})->skip(fn () => ! method_exists(Schema::getFacadeRoot(), 'hasIndex'), 'Schema::hasIndex needs Laravel 11.?');

it('memoises has() per request and forgets it on a consent or state write', function () {
    Sahmati::consents()->grant($this->ref, 'marketing');

    $first = countQueries(fn () => [Sahmati::consents()->has($this->ref, 'marketing'), Sahmati::consents()->has($this->ref, 'ads_tracking'), Sahmati::consents()->has($this->ref, 'account')]);
    expect($first)->toBeLessThanOrEqual(3);   // one state read + one latest-record read per consent purpose
    expect(countQueries(fn () => Sahmati::consents()->has($this->ref, 'marketing')))->toBe(0);

    Sahmati::consents()->withdraw($this->ref, 'marketing');
    expect(Sahmati::consents()->has($this->ref, 'marketing'))->toBeFalse();

    Sahmati::consents()->grant($this->ref, 'ads_tracking');
    expect(Sahmati::consents()->has($this->ref, 'ads_tracking'))->toBeTrue();
    Sahmati::principals()->markChild($this->ref);
    expect(Sahmati::consents()->has($this->ref, 'ads_tracking'))->toBeFalse();   // C-8 seen at once
});

it('finds the current notice in SQL and memoises it until a new one is published', function () {
    $notices = Sahmati::notices();
    $first = $notices->current('marketing');
    expect(countQueries(fn () => $notices->current('marketing')))->toBe(0);

    Carbon::setTestNow(now()->addMinute());
    $second = $notices->publish(['marketing']);
    expect($notices->current('marketing')->id)->toBe($second->id)->not->toBe($first->id)
        ->and($notices->current('ads_tracking')->id)->toBe($first->id);
});

it('does not rescan handled withdrawals in later retention runs', function () {
    $due = [];
    Event::listen(RetentionDue::class, function ($e) use (&$due) {
        $due[] = $e;
    });
    Sahmati::consents()->grant($this->ref, 'marketing');
    Sahmati::consents()->withdraw($this->ref, 'marketing');
    $other = new PrincipalRef('user', '2');
    Sahmati::consents()->grant($other, 'marketing');
    Sahmati::consents()->withdraw($other, 'marketing');
    Carbon::setTestNow(now()->addDay());
    Sahmati::consents()->grant($other, 'marketing');   // granted again: no retention event

    Carbon::setTestNow(now()->addDays(40));
    expect(Sahmati::retention()->purposeRetention())->toBe(1);
    $queries = countQueries(fn () => expect(Sahmati::retention()->purposeRetention())->toBe(0));
    expect($queries)->toBeLessThanOrEqual(2)   // one scan per consent purpose, nothing per record
        ->and($due)->toHaveCount(1);
});
