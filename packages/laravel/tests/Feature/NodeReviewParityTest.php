<?php

// Fixes from the Node package review (_claude/review/node-package-review.md, 1.5, 1.6, 1.7, 1.8)
// that apply to this package too.

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Sahmati\Laravel\Concerns\HasPersonalData;
use Sahmati\Laravel\Events\PrincipalErased;
use Sahmati\Laravel\Events\RequestOpened;
use Sahmati\Laravel\Exceptions\SahmatiException;
use Sahmati\Laravel\Facades\Sahmati;
use Sahmati\Laravel\Models\DataRequest;
use Sahmati\Laravel\Support\PrincipalRef;

class NrCustomer extends Model
{
    use HasPersonalData;

    protected $table = 'nr_customers';

    protected $guarded = [];

    protected array $personalData = ['name'];
}

beforeEach(function () {
    Schema::create('nr_customers', function (Blueprint $t) {
        $t->id();
        $t->string('name')->nullable();
        $t->timestamps();
    });
    $this->events = [];
    Event::listen(PrincipalErased::class, fn ($e) => $this->events[] = $e);
});

it('1.5: refuses an erasure that no source can carry out', function () {
    Sahmati::personalData()->http('crm', export: 'https://crm.example.test/people/{id}');   // export only
    $req = Sahmati::requests()->open(new PrincipalRef('user', '1'), 'erasure', 'otp');

    expect(fn () => Sahmati::requests()->complete($req->id))
        ->toThrow(fn (SahmatiException $e) => expect($e->errorCode)->toBe(SahmatiException::NO_ERASURE_SOURCE));
    expect($req->fresh()->status)->toBe('open')
        ->and($this->events)->toBe([])
        ->and(Sahmati::principals()->state(new PrincipalRef('user', '1'))->anonymised_at)->toBeNull();
});

it('1.5: refuses when sources exist only for another principal type', function () {
    Sahmati::personalData()->model(NrCustomer::class);
    $req = Sahmati::requests()->open(new PrincipalRef('admin', '1'), 'erasure', 'otp');

    expect(fn () => Sahmati::requests()->complete($req->id))->toThrow(SahmatiException::class);
});

it('1.6: a later erasure request erases a row that holds personal data again', function () {
    Sahmati::personalData()->model(NrCustomer::class);
    $customer = NrCustomer::query()->create(['name' => 'Asha']);

    $first = Sahmati::requests()->complete(Sahmati::requests()->open($customer, 'erasure', 'otp')->id)->fresh();
    expect($first->response['erased'])->toBe(['nr_customers/'.$customer->id])
        ->and($customer->fresh()->name)->toBeNull();

    $customer->update(['name' => 'Asha']);   // signed in again
    expect(Sahmati::retention()->eraseReleased())->toBe(0);   // the first erasure is over

    $second = Sahmati::requests()->complete(Sahmati::requests()->open($customer, 'erasure', 'otp')->id)->fresh();
    expect($second->response['erased'])->toBe(['nr_customers/'.$customer->id])
        ->and($customer->fresh()->name)->toBeNull()
        ->and(Sahmati::principals()->state($customer)->erasure_generation)->toBe(2);
});

it('1.7: inactivity erasure claims the person once and keeps going after new activity', function () {
    config()->set('sahmati.retention.inactivity', ['enabled' => true, 'period_days' => 30, 'notice_hours' => 48]);
    Sahmati::personalData()->model(NrCustomer::class);
    $customer = NrCustomer::query()->create(['name' => 'Asha']);
    $this->travelTo(now()->parse('2028-01-01'));
    Sahmati::principals()->touch($customer);
    Sahmati::holds()->add($customer, 'legal', 'Court order', now()->addDays(100));
    $this->travel(28)->days();
    expect(Sahmati::retention()->inactivityNotices())->toBe(1)
        ->and(Sahmati::retention()->inactivityNotices())->toBe(0);
    $this->travel(2)->days();

    expect(Sahmati::retention()->inactivityErasure())->toBe(1)
        ->and(Sahmati::retention()->inactivityErasure())->toBe(0)
        ->and($this->events)->toHaveCount(1)
        ->and($customer->fresh()->name)->toBe('Asha');   // held

    Sahmati::principals()->touch($customer);   // clears the notice, not the inactivity marker
    expect(Sahmati::retention()->inactivityNotices())->toBe(0);   // restricted: no new notice
    $this->travel(100)->days();
    expect(Sahmati::retention()->eraseReleased())->toBe(1)
        ->and($customer->fresh()->name)->toBeNull()
        ->and(Sahmati::principals()->state($customer)->anonymised_at)->not->toBeNull();
});

it('1.8: opens an erasure request and its restriction together, events after commit', function () {
    $seen = [];
    Event::listen(RequestOpened::class, function (RequestOpened $e) use (&$seen) {
        $seen[] = Sahmati::principals()->isRestricted(new PrincipalRef('user', '5'));
    });
    Sahmati::requests()->open(new PrincipalRef('user', '5'), 'erasure', 'otp');

    expect($seen)->toBe([true])
        ->and(DataRequest::query()->count())->toBe(1);
});
