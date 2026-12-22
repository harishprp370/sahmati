<?php

// Release-readiness review (0.2.1), applied to both packages so they stay equal.

use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Event;
use Sahmati\Laravel\Events\RetentionDue;
use Sahmati\Laravel\Facades\Sahmati;
use Sahmati\Laravel\Models\Consent;
use Sahmati\Laravel\Models\PrincipalState;
use Sahmati\Laravel\Requests\RunErasure;
use Sahmati\Laravel\Support\PrincipalRef;

beforeEach(function () {
    config(['sahmati.purposes.marketing.retention_days' => 30]);
    Sahmati::purposes()->sync();
    Sahmati::notices()->publish(['marketing']);
});

it('H-4: a deny after a withdrawal does not cancel retention.due', function () {
    Event::fake([RetentionDue::class]);
    $user = new PrincipalRef('user', '1');
    Sahmati::consents()->grant($user, 'marketing');
    Sahmati::consents()->withdraw($user, 'marketing');
    Sahmati::consents()->deny($user, 'marketing', ['source' => 'banner']);   // "Reject" on the banner later

    $this->travel(31)->days();
    Sahmati::retention()->purposeRetention();

    Event::assertDispatchedTimes(RetentionDue::class, 1);
});

it('H-4: a later grant cancels retention.due even when its id and time sort earlier (clock skew)', function () {
    Event::fake([RetentionDue::class]);
    $user = new PrincipalRef('user', '1');
    Sahmati::consents()->grant($user, 'marketing');
    Sahmati::consents()->withdraw($user, 'marketing');
    $regrant = Sahmati::consents()->grant($user, 'marketing');
    // Server B's clock was behind: a smaller id and an earlier time, but the next seq.
    Consent::query()->whereKey($regrant->id)->toBase()->update(['id' => '00000000000000000000000000', 'at' => now()->subMonth()]);

    $this->travel(31)->days();
    Sahmati::retention()->purposeRetention();

    Event::assertNotDispatched(RetentionDue::class);
});

it('runs one erasure job per request at a time', function () {
    $middleware = (new RunErasure('01J0000000000000000000000R'))->middleware();

    expect($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(WithoutOverlapping::class)
        ->and($middleware[0]->key)->toBe('sahmati-erasure:01J0000000000000000000000R');
});

it('records on the request when every retry of an erasure failed, and clears it on the next attempt', function () {
    $user = new PrincipalRef('user', '1');
    Sahmati::personalData()->handler('records', export: fn () => [], erase: fn () => throw new RuntimeException('source down'), for: 'user');
    $request = Sahmati::requests()->open($user, 'erasure', identityMethod: 'otp');
    try {
        Sahmati::requests()->complete($request);
    } catch (RuntimeException) {
        // the sync queue runs the job now; it fails
    }

    (new RunErasure($request->id))->failed(new RuntimeException('source down'));
    $progress = $request->fresh()->progress;
    expect($request->fresh()->status)->toBe('in_progress')
        ->and($progress['failed_error'])->toBe('source down')
        ->and($progress)->toHaveKey('failed_at');

    Sahmati::personalData()->handler('records', export: fn () => [], erase: fn () => [], for: 'user');
    Sahmati::requests()->complete($request->fresh());
    expect($request->fresh()->status)->toBe('completed')
        ->and($request->fresh()->progress ?? [])->not->toHaveKey('failed_at');
});

it('H-6: running the same erasure twice starts one generation', function () {
    $user = new PrincipalRef('user', '1');
    $runs = 0;
    Sahmati::personalData()->handler('records', export: fn () => [], erase: function () use (&$runs) {
        if (++$runs === 1) {
            throw new RuntimeException('first try fails');
        }

        return [];
    }, for: 'user');
    $request = Sahmati::requests()->open($user, 'erasure', identityMethod: 'otp');
    try {
        Sahmati::requests()->complete($request);
    } catch (RuntimeException) {
    }
    Sahmati::requests()->runErasure($request->id);   // the retry

    expect((int) PrincipalState::query()->where($user->columns())->value('erasure_generation'))->toBe(1)
        ->and($request->fresh()->status)->toBe('completed');
});
