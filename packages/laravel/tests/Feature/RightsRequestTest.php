<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Sahmati\Laravel\Concerns\HasPersonalData;
use Sahmati\Laravel\Events\PrincipalErased;
use Sahmati\Laravel\Events\RequestOverdue;
use Sahmati\Laravel\Facades\Sahmati;
use Sahmati\Laravel\Models\Nominee;
use Sahmati\Laravel\Support\PrincipalRef;

class TestCustomer extends Model
{
    use HasPersonalData;

    protected $table = 'customers';

    protected $guarded = [];

    protected array $personalData = ['name', 'email', 'pan' => 'encrypt|mask'];

    public function getMorphClass(): string
    {
        return 'customer';
    }
}

class TestOrder extends Model
{
    use HasPersonalData;

    protected $table = 'orders';

    protected $guarded = [];

    protected array $personalData = ['address'];
}

class TestNote extends Model
{
    use HasPersonalData;

    protected $table = 'notes';

    protected $guarded = [];

    protected array $personalData = ['body'];

    protected bool $deleteOnErasure = true;
}

beforeEach(function () {
    Schema::create('customers', function (Blueprint $t) {
        $t->id();
        $t->string('name')->nullable();
        $t->string('email')->nullable();
        $t->text('pan')->nullable();
        $t->timestamps();
    });
    Schema::create('orders', function (Blueprint $t) {
        $t->id();
        $t->unsignedBigInteger('customer_id');
        $t->string('address')->nullable();
        $t->timestamps();
    });
    Schema::create('notes', function (Blueprint $t) {
        $t->id();
        $t->unsignedBigInteger('customer_id');
        $t->text('body')->nullable();
        $t->timestamps();
    });

    Sahmati::personalData()
        ->model(TestCustomer::class)
        ->model(TestOrder::class, 'customer_id')
        ->model(TestNote::class, 'customer_id');

    $this->customer = TestCustomer::query()->create(['name' => 'Asha', 'email' => 'asha@example.test', 'pan' => 'ABCDE1234F']);
    $this->order1 = TestOrder::query()->create(['customer_id' => $this->customer->id, 'address' => '12 MG Road']);
    $this->order2 = TestOrder::query()->create(['customer_id' => $this->customer->id, 'address' => '4 Park St']);
    TestNote::query()->create(['customer_id' => $this->customer->id, 'body' => 'Prefers calls']);
});

it('encrypts and masks marked fields (Rule 6(1)(a))', function () {
    $raw = DB::table('customers')->value('pan');

    expect($raw)->not->toBe('ABCDE1234F')
        ->and(Crypt::decryptString($raw))->toBe('ABCDE1234F')
        ->and($this->customer->masked('pan'))->toBe('••••••234F');
});

it('exports personal data, consents and sharing for access requests (s.11, R-4)', function () {
    Sahmati::notices()->publish(['marketing']);
    Sahmati::consent($this->customer, 'marketing')->grant();
    Sahmati::logs()->share($this->customer, 'mailer', ['email'], 'marketing');

    $request = Sahmati::requests()->open($this->customer, 'access', 'session');
    $done = Sahmati::requests()->complete($request);

    $export = $done->response['export'];
    expect($done->response['contact'])->toBe(config('sahmati.contact'))
        ->and($export['personal_data']['customers'][0]['pan'])->toBe('ABCDE1234F')
        ->and($export['personal_data']['orders'])->toHaveCount(2)
        ->and($export['processing']['purposes']['marketing']['consent'])->toBe('granted')
        ->and($export['shared_with'][0]['recipient_id'])->toBe('mailer');
});

it('erases what is not held and keeps what is (R-3, Rule 8(3))', function () {
    Event::fake([PrincipalErased::class]);
    Sahmati::log($this->customer, 'create', 'account', $this->order1->personalDataResource());

    $request = Sahmati::requests()->open($this->customer, 'erasure', 'session');
    $done = Sahmati::requests()->complete($request);

    expect($this->customer->fresh()->name)->toBeNull()
        ->and($this->order1->fresh()->address)->toBe('12 MG Road')     // held for a year
        ->and($this->order2->fresh()->address)->toBeNull()
        ->and(TestNote::query()->count())->toBe(0)                      // opted into delete
        ->and($done->response['holds'][0]['kind'])->toBe('rule_8_3')
        ->and(Sahmati::principals()->state($this->customer)->anonymised_at)->toBeNull();

    Event::assertDispatched(PrincipalErased::class, fn ($e) => $e->processors === ['mailer']);
});

it('marks the person anonymised when nothing is held', function () {
    $done = Sahmati::requests()->complete(Sahmati::requests()->open($this->customer, 'erasure', 'session'));

    expect($done->response['holds'] ?? [])->toBe([])
        ->and(Sahmati::principals()->state($this->customer)->anonymised_at)->not->toBeNull();
});

it('respects legal holds (s.8(7))', function () {
    Sahmati::holds()->add($this->customer, 'legal', 'PMLA record keeping, 5 years', now()->addYears(5));

    $done = Sahmati::requests()->complete(Sahmati::requests()->open($this->customer, 'erasure', 'session'));

    expect($this->customer->fresh()->name)->toBe('Asha')
        ->and($done->response['holds'][0]['law_ref'])->toBe('PMLA record keeping, 5 years');
});

it('adds a nominee on a nomination request (s.14, R-8)', function () {
    $request = Sahmati::requests()->open($this->customer, 'nomination', 'session', ['name' => 'Ravi', 'contact' => 'ravi@example.test']);
    Sahmati::requests()->complete($request);

    expect(Nominee::query()->where(PrincipalRef::from($this->customer)->columns())->value('name'))->toBe('Ravi');
});

it('fires overdue events from the command (R-7)', function () {
    Event::fake([RequestOverdue::class]);
    Sahmati::requests()->open($this->customer, 'grievance', 'session');

    $this->travel(31)->days();
    $this->artisan('sahmati:deadlines')->assertSuccessful();
    $this->artisan('sahmati:deadlines')->assertSuccessful();

    Event::assertDispatchedTimes(RequestOverdue::class, 1);
});

it('writes a sharing log entry and holds the share (L-1, H-1)', function () {
    Sahmati::logs()->share($this->customer, 'mailer', ['email'], 'marketing');

    expect(Sahmati::holds()->isHeld($this->customer, 'share/mailer'))->toBeTrue();
});
