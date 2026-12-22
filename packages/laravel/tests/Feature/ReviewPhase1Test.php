<?php

// Fixes from the December 2026 review, phase 1 (_claude/review/laravel-package-review.md, 1.1–1.7).

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Sahmati\Laravel\Concerns\HasPersonalData;
use Sahmati\Laravel\Events\ConsentWithdrawn;
use Sahmati\Laravel\Exceptions\SahmatiException;
use Sahmati\Laravel\Facades\Sahmati;
use Sahmati\Laravel\Holds\HoldManager;
use Sahmati\Laravel\Models\PrincipalState;
use Sahmati\Laravel\PersonalData\PersonalDataRegistry;
use Sahmati\Laravel\Purposes\PurposeRegistry;
use Sahmati\Laravel\Support\PrincipalRef;

class P1Order extends Model
{
    use HasPersonalData;

    protected $table = 'p1_orders';

    protected $guarded = [];

    protected array $personalData = ['address'];
}

it('1.1: unticking a granted purpose in a form withdraws and tells processors', function () {
    Sahmati::notices()->publish(['marketing']);
    Sahmati::consents()->grant(['type' => 'user', 'id' => '1'], 'marketing');
    $seen = [];
    Event::listen(ConsentWithdrawn::class, function ($e) use (&$seen) {
        $seen[] = $e;
    });

    $record = Sahmati::consents()->deny(['type' => 'user', 'id' => '1'], 'marketing');

    expect($record->action)->toBe('withdraw')
        ->and($seen)->toHaveCount(1)
        ->and($seen[0]->processors)->toBe(app(PurposeRegistry::class)->processorsFor('marketing'))
        ->and(Sahmati::consents()->state(['type' => 'user', 'id' => '1'], 'marketing'))->toBe('withdrawn');
});

it('1.3: start() never reopens a closed request', function () {
    $r = Sahmati::requests()->open(['type' => 'user', 'id' => '2'], 'grievance', 'session');
    Sahmati::requests()->reject($r, 'frivolous');

    expect(fn () => Sahmati::requests()->start($r->id))
        ->toThrow(fn (SahmatiException $e) => expect($e->errorCode)->toBe(SahmatiException::REQUEST_CLOSED));
    expect($r->fresh()->status)->toBe('rejected');

    $open = Sahmati::requests()->open(['type' => 'user', 'id' => '2'], 'grievance', 'session');
    expect(Sahmati::requests()->start($open->id)->status)->toBe('in_progress');
});

it('1.6: one state row per person, enforced by the database', function () {
    Sahmati::principals()->markChild(['type' => 'user', 'id' => '3']);
    Sahmati::principals()->set(['type' => 'user', 'id' => '3'], ['last_activity_at' => now()]);
    expect(PrincipalState::query()->count())->toBe(1);

    expect(fn () => PrincipalState::query()->create(['principal_type' => 'user', 'principal_id' => '3']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('1.7: a child model whose owner type is unknown fails loudly instead of being skipped', function () {
    Schema::create('p1_orders', function (Blueprint $t) {
        $t->id();
        $t->string('user_id');
        $t->string('address')->nullable();
        $t->timestamps();
    });
    P1Order::query()->create(['user_id' => '4', 'address' => '1 MG Road']);
    $registry = app(PersonalDataRegistry::class);
    $registry->model(P1Order::class, 'user_id');   // no principal model registered, no for:

    expect(fn () => $registry->export(new PrincipalRef('user', '4')))
        ->toThrow(LogicException::class, 'register the principal model first');

    // With for: it works, and a class name is accepted as well as an alias.
    $fresh = new PersonalDataRegistry(app(HoldManager::class), app('config'));
    $fresh->model(P1Order::class, 'user_id', for: 'user');
    expect($fresh->export(new PrincipalRef('user', '4'))['p1_orders'])->toHaveCount(1);
});
