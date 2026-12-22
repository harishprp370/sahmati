<?php

// Fixes from the December 2026 review, phase 2 (_claude/review/laravel-package-review.md, 1.2 and 1.4).

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Sahmati\Laravel\Concerns\HasPersonalData;
use Sahmati\Laravel\Events\PrincipalErased;
use Sahmati\Laravel\Facades\Sahmati;
use Sahmati\Laravel\Models\Erasure;
use Sahmati\Laravel\Models\ProcessorNotification;
use Sahmati\Laravel\Processors\ProcessorNotifier;
use Sahmati\Laravel\Support\PrincipalRef;

class P2Customer extends Model
{
    use HasPersonalData;

    protected $table = 'p2_customers';

    protected $guarded = [];

    protected array $personalData = ['name', 'email'];
}

class P2Order extends Model
{
    use HasPersonalData;

    protected $table = 'p2_orders';

    protected $guarded = [];

    protected array $personalData = ['address'];
}

beforeEach(function () {
    Schema::create('p2_customers', function (Blueprint $t) {
        $t->id();
        $t->string('name')->nullable();
        $t->string('email')->nullable();
        $t->timestamps();
    });
    Schema::create('p2_orders', function (Blueprint $t) {
        $t->id();
        $t->string('p2_customer_id');
        $t->string('address')->nullable();
        $t->timestamps();
    });
    Sahmati::personalData()->model(P2Customer::class)->model(P2Order::class, 'p2_customer_id');
    $this->customer = P2Customer::query()->create(['name' => 'Asha', 'email' => 'asha@example.test']);
    $this->order = P2Order::query()->create(['p2_customer_id' => (string) $this->customer->id, 'address' => '1 MG Road']);
    $this->events = [];
    Event::listen(PrincipalErased::class, fn ($e) => $this->events[] = $e);
});

it('1.2: the retention job erases each resource once, and reports only newly released items', function () {
    $ref = new PrincipalRef($this->customer->getMorphClass(), (string) $this->customer->id);
    Sahmati::log($ref, 'create', 'account', $this->order->personalDataResource());   // order held a year (Rule 8(3))

    $req = Sahmati::requests()->open($ref, 'erasure', 'otp');
    Sahmati::requests()->complete($req->id);
    expect($this->events)->toHaveCount(1)
        ->and($this->events[0]->items)->toBe([$this->customer->personalDataResource()])
        ->and($this->order->fresh()->address)->toBe('1 MG Road');   // still held

    // Daily runs during the hold: nothing new, so nothing happens. (Before the fix: an event and webhooks every day.)
    foreach (range(1, 3) as $day) {
        $this->travel(1)->days();
        Sahmati::retention()->run();
    }
    expect($this->events)->toHaveCount(1);

    // The hold ends: the order is erased once, reported once, without telling processors again.
    $this->travel(366)->days();
    Sahmati::retention()->run();
    Sahmati::retention()->run();
    expect($this->events)->toHaveCount(2)
        ->and($this->events[1]->items)->toBe([$this->order->personalDataResource()])
        ->and($this->events[1]->processors)->toBe([])
        ->and($this->order->fresh()->address)->not->toBe('1 MG Road')
        ->and(Erasure::query()->count())->toBe(2)
        ->and(Sahmati::principals()->state($ref)->anonymised_at)->not->toBeNull();
});

it('1.4: identifiers captured before the first attempt survive a failed source and a retry', function () {
    $up = false;
    Http::fake([
        'crm.test/*' => function () use (&$up) {
            return $up ? Http::response('', 204) : Http::response('down', 503);
        },
        'mail.test/*' => Http::response(['ok' => true]),
    ]);
    config()->set('sahmati.processors', ['mailer' => ['name' => 'Mailer', 'purposes' => ['marketing'], 'notify' => ['webhook' => 'https://mail.test/hook', 'secret' => 's']]]);
    Sahmati::processors()->identifyUsing(fn (PrincipalRef $r) => ['email' => P2Customer::find($r->id)?->email]);
    Sahmati::personalData()->http('crm', erase: 'https://crm.test/people/{id}');

    $req = Sahmati::requests()->open($this->customer, 'erasure', 'otp');
    expect(fn () => Sahmati::requests()->complete($req->id))->toThrow(RuntimeException::class);
    expect($this->customer->fresh()->email)->not->toBe('asha@example.test');   // our row is already anonymised

    // A new process (queue retry): the in-memory capture is gone, the stored one is used.
    app()->forgetInstance(ProcessorNotifier::class);
    $up = true;
    Sahmati::requests()->complete($req->id);

    // What the processor received (the stored copy drops identifiers once delivered).
    Http::assertSent(fn ($r) => str_contains($r->url(), 'mail.test')
        && ($r->data()['event'] ?? null) === 'principal.erased'
        && ($r->data()['identifiers'] ?? null) === ['email' => 'asha@example.test']);
    expect(ProcessorNotification::query()->where('event', 'principal.erased')->sole()->status)->toBe('delivered')
        ->and($req->fresh()->status)->toBe('completed')
        ->and($req->fresh()->progress)->not->toHaveKey('identifiers');   // dropped once done
});

it('1.4: an erasure never runs external calls inside an open transaction', function () {
    $levels = [];
    Sahmati::personalData()->handler('probe', export: fn () => [], erase: function () use (&$levels) {
        $levels[] = DB::transactionLevel();

        return [];
    });
    $req = Sahmati::requests()->open($this->customer, 'erasure', 'otp');
    Sahmati::requests()->complete($req->id);

    expect($levels)->toBe([0]);
});
