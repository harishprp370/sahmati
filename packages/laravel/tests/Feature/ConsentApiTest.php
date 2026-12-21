<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Sahmati\Laravel\Concerns\HasConsents;
use Sahmati\Laravel\Events\ConsentWithdrawn;
use Sahmati\Laravel\Facades\Sahmati;
use Sahmati\Laravel\Models\Consent;
use Sahmati\Laravel\Models\Notice;
use Sahmati\Laravel\Models\Purpose;

class ConsentTestUser extends User
{
    use HasConsents;

    protected $guarded = [];
}

function testUser(int $id = 1): ConsentTestUser
{
    return (new ConsentTestUser)->forceFill(['id' => $id]);
}

beforeEach(function () {
    Sahmati::notices()->publish(['marketing']);

    Route::middleware('sahmati.consent:marketing')->get('/newsletter', fn () => 'ok');
});

it('works through the model trait', function () {
    $user = testUser();

    expect($user->hasConsent('marketing'))->toBeFalse();

    $user->consent('marketing')->grant();
    expect($user->hasConsent('marketing'))->toBeTrue()
        ->and($user->consent('marketing')->state())->toBe('granted');

    $user->consent('marketing')->withdraw();
    expect($user->hasConsent('marketing'))->toBeFalse()
        ->and($user->consentHistory('marketing'))->toHaveCount(2);
});

it('guards routes with middleware (G-1, G-2)', function () {
    $this->get('/newsletter')->assertStatus(401);

    $user = testUser();
    $this->actingAs($user)->get('/newsletter')->assertStatus(403);

    $user->consent('marketing')->grant();
    $this->actingAs($user)->get('/newsletter')->assertOk();
});

it('never updates a consent record (C-1)', function () {
    $record = testUser()->consent('marketing')->grant();

    expect(fn () => $record->update(['action' => 'deny']))->toThrow(LogicException::class);
});

it('never changes a published notice (N-2)', function () {
    $notice = Notice::query()->first();

    expect(fn () => $notice->update(['body' => 'changed']))->toThrow(LogicException::class);
});

it('versions notices per purpose set', function () {
    $second = Sahmati::notices()->publish(['marketing']);

    expect($second->version)->toBe(2)
        ->and(Sahmati::notices()->current('marketing')->id)->toBe($second->id);
});

it('links consent to the notice the person saw', function () {
    $first = Sahmati::notices()->current('marketing');
    Sahmati::notices()->publish(['marketing']);

    $record = testUser()->consent('marketing')->grant(options: ['notice_id' => $first->id]);

    expect($record->notice_id)->toBe($first->id);
});

it('tells listeners which processors to stop (C-9)', function () {
    Event::fake([ConsentWithdrawn::class]);
    $user = testUser();
    $user->consent('marketing')->grant();
    $user->consent('marketing')->withdraw();

    Event::assertDispatched(ConsentWithdrawn::class, fn ($e) => $e->processors === ['mailer']);
});

it('fails closed when the store is unreachable (G-3)', function () {
    $user = testUser();
    $user->consent('marketing')->grant();
    config()->set('database.connections.testing.database', '/no/such/dir/db.sqlite');
    DB::purge('testing');

    expect($user->hasConsent('marketing'))->toBeFalse();

    config()->set('sahmati.consent.on_failure', 'open');
    expect($user->hasConsent('marketing'))->toBeTrue();
});

it('syncs purposes from config', function () {
    $this->artisan('sahmati:sync')->assertSuccessful();

    expect(Purpose::query()->pluck('key')->sort()->values()->all())->toBe(['account', 'ads_tracking', 'marketing']);
});

it('stores who and how for proof (s.6(10))', function () {
    testUser(7)->consent('marketing')->grant('app', ['ip' => '10.0.0.1', 'user_agent' => 'TestAgent']);

    $record = Consent::query()->first();
    expect($record->principal_id)->toBe('7')
        ->and($record->source)->toBe('app')
        ->and($record->ip)->toBe('10.0.0.1')
        ->and($record->notice_id)->not->toBeNull();
});
