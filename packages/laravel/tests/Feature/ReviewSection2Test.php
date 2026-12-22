<?php

// The Node review's section 2 and item 1.9, applied to both packages so they stay equal.

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Sahmati\Laravel\Consent\ConsentMemo;
use Sahmati\Laravel\Exceptions\SahmatiException;
use Sahmati\Laravel\Facades\Sahmati;
use Sahmati\Laravel\Models\Consent;
use Sahmati\Laravel\Models\DataRequest;
use Sahmati\Laravel\Models\Marker;
use Sahmati\Laravel\Models\Nominee;
use Sahmati\Laravel\Models\Notice;
use Sahmati\Laravel\Support\InsertOnce;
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
    expect(Sahmati::validateConfig())->toContain('processors.mailer.notify.webhook must be an https:// URL (it carries personal data).')
        ->toContain('processors.mailer.notify.timeout must be a positive number of seconds.');
});

it('2.2: only unique-key violations count as already there', function () {
    $row = ['id' => (string) Str::ulid(), 'key' => 'k', 'at' => now(), 'created_at' => now(), 'updated_at' => now()];
    expect(InsertOnce::into(Marker::query(), $row))->toBeTrue()
        ->and(InsertOnce::into(Marker::query(), ['id' => (string) Str::ulid()] + $row))->toBeFalse();
    expect(fn () => InsertOnce::into(Marker::query(), ['id' => (string) Str::ulid(), 'key' => null] + $row))
        ->toThrow(QueryException::class);
});

it('2.3: an erasure clears request details, consent ip and user agent, and nominees', function () {
    Sahmati::personalData()->handler('records', export: fn () => [], erase: fn () => [], for: 'user');
    Sahmati::notices()->publish(['marketing']);
    $ref = new PrincipalRef('user', '1');
    Sahmati::consents()->grant($ref, 'marketing', ['ip' => '10.0.0.1', 'user_agent' => 'Firefox']);
    Sahmati::requests()->complete(Sahmati::requests()->open($ref, 'nomination', 'otp', ['name' => 'Asha', 'contact' => 'asha@example.test']));
    Sahmati::requests()->complete(Sahmati::requests()->open($ref, 'grievance', 'otp', ['message' => 'My phone is 98765']));
    Sahmati::requests()->complete(Sahmati::requests()->open($ref, 'erasure', 'otp', ['message' => 'Delete me']));

    expect(Consent::query()->get(['ip', 'user_agent'])->toArray())->toBe([['ip' => null, 'user_agent' => null]])
        ->and(DataRequest::query()->whereNotNull('details')->count())->toBe(0);
    $nominee = Nominee::query()->sole();
    expect($nominee->name)->toBe('')->and($nominee->contact)->toBe('')->and($nominee->revoked_at)->not->toBeNull();
});

it('2.4: access exports expire after requests.export_days', function () {
    $req = Sahmati::requests()->complete(Sahmati::requests()->open(new PrincipalRef('user', '1'), 'access', 'session'));
    Carbon::setTestNow(now()->addDays(29));
    expect(Sahmati::retention()->run()['exports_expired'])->toBe(0);
    Carbon::setTestNow(now()->addDays(2));
    expect(Sahmati::retention()->run()['exports_expired'])->toBe(1)
        ->and(Sahmati::retention()->run()['exports_expired'])->toBe(0)
        ->and($req->fresh()->response)->toBe(['contact' => config('sahmati.contact'), 'export' => 'expired']);
});

it('2.5: prunes old logs, closed requests and ended holds only when configured', function () {
    config()->set('sahmati.retention.prune_after_days', 400);
    $ref = new PrincipalRef('user', '1');
    Sahmati::log($ref, 'read', 'account', 'orders/1');
    Sahmati::requests()->reject(Sahmati::requests()->open($ref, 'grievance', 'otp'), 'frivolous');
    Sahmati::requests()->reject(Sahmati::requests()->open(new PrincipalRef('user', '2'), 'erasure', 'otp'), 'unverifiable');
    Carbon::setTestNow(now()->addDays(399));
    expect(Sahmati::retention()->prune())->toBe(0);
    Carbon::setTestNow(now()->addDays(766));
    expect(Sahmati::retention()->prune())->toBe(3)
        ->and(DataRequest::query()->pluck('type')->all())->toBe(['erasure']);
    config()->set('sahmati.retention.prune_after_days', 100);
    expect(implode(' ', Sahmati::validateConfig()))->toContain('prune_after_days');
});

it('2.7: notice versions are unique per locale and purposes', function () {
    $a = Sahmati::notices()->publish(['marketing']);
    $b = Sahmati::notices()->publish(['marketing']);
    expect([$a->version, $b->version])->toBe([1, 2])
        ->and($a->toArray())->not->toHaveKey('scope_hash');
    expect(fn () => Notice::query()->create($a->only(['purpose_keys', 'locale', 'body', 'data_items', 'withdraw_url', 'rights_url', 'complaint_info', 'contact']) + ['version' => 2, 'scope_hash' => $a->scope_hash]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('2.10: the latest record is the last one written, whatever the server clock says', function () {
    Sahmati::notices()->publish(['marketing']);
    $ref = new PrincipalRef('user', '1');
    Sahmati::consents()->grant($ref, 'marketing');
    Carbon::setTestNow(now()->subHour());   // a server whose clock is an hour behind
    expect(Sahmati::consents()->withdraw($ref, 'marketing'))->not->toBeNull()
        ->and(Sahmati::consents()->state($ref, 'marketing'))->toBe('withdrawn');
    app(ConsentMemo::class)->flush();
    expect(Sahmati::consents()->has($ref, 'marketing'))->toBeFalse()
        ->and(Consent::query()->orderBy('seq')->pluck('seq')->all())->toBe([1, 2]);
});

it('2.11: has() reports errors instead of hiding them', function () {
    $reported = [];
    app(ExceptionHandler::class)->reportable(function (Throwable $e) use (&$reported) {
        $reported[] = $e;
    });
    Schema::drop('sahmati_consents');
    expect(Sahmati::consents()->has(new PrincipalRef('user', '1'), 'marketing'))->toBeFalse()
        ->and($reported)->toHaveCount(1);
});

it('2.12: child_exemption must name the Fourth Schedule, and a blank one is no exemption', function () {
    config()->set('sahmati.purposes.ads_tracking.child_exemption', 'yes');
    expect(implode(' ', Sahmati::validateConfig()))->toContain('child_exemption');
    config()->set('sahmati.purposes.ads_tracking.child_exemption', 'Fourth Schedule, Part A, item 4');
    expect(Sahmati::validateConfig())->toBe([]);
    config()->set('sahmati.purposes.ads_tracking.child_exemption', '');
    expect(Sahmati::purposes()->blockedForChildren('ads_tracking'))->toBeTrue();
});

it('2.14: a second withdrawal of the same grant is refused by the database', function () {
    Sahmati::notices()->publish(['marketing']);
    $ref = new PrincipalRef('user', '1');
    $grant = Sahmati::consents()->grant($ref, 'marketing');
    // Another server saved its withdrawal right after this one read the grant:
    Consent::query()->create($ref->columns() + ['purpose_key' => 'marketing', 'notice_id' => $grant->notice_id,
        'action' => 'withdraw', 'actor' => 'self', 'source' => 'web', 'at' => now(), 'seq' => 2]);
    expect(fn () => Consent::query()->create($ref->columns() + ['purpose_key' => 'marketing', 'notice_id' => $grant->notice_id,
        'action' => 'withdraw', 'actor' => 'self', 'source' => 'web', 'at' => now(), 'seq' => 2]))
        ->toThrow(UniqueConstraintViolationException::class);
    expect(Sahmati::consents()->withdraw($ref, 'marketing'))->toBeNull();
});

it('moves breaches open, reported, closed only (2.21, B-5)', function () {
    $b = Sahmati::breaches()->record(['kind' => 'integrity', 'description' => 'Corrupted ledger']);
    expect(fn () => Sahmati::breaches()->close($b->id))->toThrow(SahmatiException::class, 'needs it to be reported')
        ->and(fn () => Sahmati::breaches()->close('01JZZZZZZZZZZZZZZZZZZZZZZZ'))->toThrow(SahmatiException::class, 'not found');
    Sahmati::breaches()->markReported($b->id, ['cause' => 'Bad ACL']);
    expect(fn () => Sahmati::breaches()->extend($b->id, now()->addDays(10)))->toThrow(SahmatiException::class)
        ->and(Sahmati::breaches()->close($b)->status)->toBe('closed')
        ->and(fn () => Sahmati::breaches()->markReported($b->id))->toThrow(SahmatiException::class)
        ->and(fn () => Sahmati::breaches()->markInitialNotice($b->id))->toThrow(SahmatiException::class);
});

it('records who handled a request (2.22)', function () {
    $u = new PrincipalRef('user', '1');
    $r = Sahmati::requests()->open($u, 'grievance', 'otp');
    expect(Sahmati::requests()->start($r, by: 'staff:7')->handled_by)->toBe('staff:7')
        ->and(Sahmati::requests()->complete($r->id, [], by: 'staff:9')->handled_by)->toBe('staff:9');
    $r2 = Sahmati::requests()->open($u, 'grievance', 'otp');
    expect(Sahmati::requests()->reject($r2, 'frivolous', by: 'staff:3')->handled_by)->toBe('staff:3');
});

it('does not reject an erasure that has started (2.23)', function () {
    $u = new PrincipalRef('user', '1');
    Sahmati::personalData()->handler('flaky', export: fn () => [], erase: fn () => throw new RuntimeException('down'), for: 'user');
    $r = Sahmati::requests()->open($u, 'erasure', 'otp');
    try {
        Sahmati::requests()->complete($r);
    } catch (RuntimeException) {
    }
    expect(fn () => Sahmati::requests()->reject($r->id, 'frivolous'))->toThrow(SahmatiException::class, 'started erasing')
        ->and(Sahmati::principals()->isRestricted($u))->toBeTrue();
});
