<?php

// The Node review's section 2 and item 1.9, applied to both packages so they stay equal.

use Illuminate\Support\Carbon;
use Sahmati\Laravel\Facades\Sahmati;
use Sahmati\Laravel\Support\PrincipalRef;

it('only passes people to the erase handlers when a hold has ended (1.9)', function () {
    $calls = [];
    $data = ['1' => ['a/1', 'b/1'], '2' => ['a/2']];
    Sahmati::personalData()->handler('records', export: fn () => [], erase: function (PrincipalRef $ref, Closure $isHeld) use (&$calls, $data) {
        $calls[] = $ref->id;

        return array_values(array_filter($data[$ref->id] ?? [], fn ($r) => ! $isHeld($r)));
    }, for: 'user');
    Sahmati::holds()->add(new PrincipalRef('user', '1'), 'legal', 'court order', now()->addMonths(3), ['b/1']);
    foreach (['1', '2'] as $id) {
        Sahmati::requests()->complete(Sahmati::requests()->open(new PrincipalRef('user', $id), 'erasure', 'otp'));
    }

    $calls = [];
    Sahmati::retention()->eraseReleased();
    Sahmati::retention()->eraseReleased();
    expect($calls)->toBe([]);   // 1 is held, 2 is anonymised: nobody is scanned

    Carbon::setTestNow(now()->addMonths(4));   // the hold has ended
    expect(Sahmati::retention()->eraseReleased())->toBe(1)
        ->and($calls)->toBe(['1'])
        ->and(Sahmati::principals()->state(new PrincipalRef('user', '1'))->anonymised_at)->not->toBeNull();
    Sahmati::retention()->eraseReleased();
    expect($calls)->toBe(['1']);
});

it('validates processor notify settings like Node', function () {
    config()->set('sahmati.processors.mailer.notify', ['webhook' => 'ftp://x', 'class' => 'X']);
    expect(Sahmati::validateConfig())->toContain('processors.mailer.notify needs exactly one of webhook or class.');
    config()->set('sahmati.processors.mailer.notify', ['webhook' => 'not a url', 'timeout' => 0]);
    expect(Sahmati::validateConfig())->toContain('processors.mailer.notify.webhook must be an http(s) URL.')
        ->toContain('processors.mailer.notify.timeout must be a positive number of seconds.');
});
