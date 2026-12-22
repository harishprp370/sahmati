<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Sahmati\Laravel\Concerns\HasPersonalData;
use Sahmati\Laravel\Events\BreachReportDueSoon;
use Sahmati\Laravel\Exceptions\SahmatiException;
use Sahmati\Laravel\Facades\Sahmati;
use Sahmati\Laravel\Ui\PrivacyCentre;

class FixCustomer extends Model
{
    use HasPersonalData, SoftDeletes;

    protected $table = 'fix_customers';

    protected $guarded = [];

    protected array $personalData = ['name', 'phone' => 'encrypt'];
}

class FixAdmin extends Model
{
    use HasPersonalData;

    protected $table = 'fix_admins';

    protected $guarded = [];

    protected array $personalData = ['name'];
}

beforeEach(function () {
    foreach (['fix_customers', 'fix_admins'] as $table) {
        Schema::create($table, function (Blueprint $t) use ($table) {
            $t->id();
            $t->string('name')->nullable();
            $t->text('phone')->nullable();
            $t->timestamps();
            if ($table === 'fix_customers') {
                $t->softDeletes();
            }
        });
    }
    Sahmati::personalData()->model(FixCustomer::class)->model(FixAdmin::class);
    $this->customer = FixCustomer::query()->create(['name' => 'Asha', 'phone' => '9876543210']);
    $this->admin = FixAdmin::query()->create(['name' => 'Admin One']);   // same id 1
});

it('does not erase after a rejected erasure request', function () {
    $req = Sahmati::requests()->open($this->customer, 'erasure', 'otp');
    Sahmati::requests()->reject($req, 'unverifiable');

    expect(Sahmati::principals()->state($this->customer)->restricted_at)->toBeNull();
    Sahmati::retention()->run();
    expect($this->customer->fresh()->name)->toBe('Asha');
});

it('never mixes principals of different types with the same id', function () {
    expect($this->customer->id)->toBe($this->admin->id);

    $export = Sahmati::requests()->export($this->customer);
    expect($export['personal_data']['fix_admins'])->toBe([]);

    Sahmati::requests()->complete(Sahmati::requests()->open($this->customer, 'erasure', 'otp'));
    expect($this->admin->fresh()->name)->toBe('Admin One');
});

it('stores access exports encrypted and wipes them on erasure', function () {
    $access = Sahmati::requests()->complete(Sahmati::requests()->open($this->customer, 'access', 'session'));
    $raw = DB::table('sahmati_data_requests')->where('id', $access->id)->value('response');
    expect($raw)->not->toContain('9876543210')->not->toContain('Asha');

    Sahmati::requests()->complete(Sahmati::requests()->open($this->customer, 'erasure', 'otp'));
    expect($access->fresh()->response['export'])->toBe('erased');
});

it('really removes soft-deleted rows', function () {
    config()->set('sahmati.erasure.mode', 'delete');
    $this->customer->delete();   // soft delete: data still there

    Sahmati::requests()->complete(Sahmati::requests()->open($this->customer, 'erasure', 'otp'));
    expect(FixCustomer::withTrashed()->find($this->customer->id))->toBeNull();
});

it('refuses to complete or reject a closed request', function () {
    $req = Sahmati::requests()->complete(Sahmati::requests()->open($this->customer, 'access', 'session'));

    expect(fn () => Sahmati::requests()->complete($req))->toThrow(SahmatiException::class)
        ->and(fn () => Sahmati::requests()->reject($req, 'other'))->toThrow(SahmatiException::class);
});

it('keeps held purposes allowed while restricted (R-2)', function () {
    Sahmati::holds()->add($this->customer, 'legal', 'GST Act s.36', now()->addYears(6), ['purpose:account']);
    Sahmati::requests()->open($this->customer, 'erasure', 'otp');

    expect(Sahmati::consents()->has($this->customer, 'account'))->toBeTrue()
        ->and(Sahmati::consents()->has($this->customer, 'marketing'))->toBeFalse();
});

it('denies an unknown purpose instead of erroring', function () {
    expect(Sahmati::consents()->has($this->customer, 'no_such_purpose'))->toBeFalse();
});

it('re-arms breach reminders after an extension', function () {
    Event::fake([BreachReportDueSoon::class]);
    $breach = Sahmati::breaches()->record(['kind' => 'integrity', 'description' => 'x']);
    $this->travel(50)->hours();
    Sahmati::checkDeadlines();

    Sahmati::breaches()->extend($breach, now()->addDays(5));
    $this->travel(98)->hours();
    Sahmati::checkDeadlines();

    Event::assertDispatchedTimes(BreachReportDueSoon::class, 2);
    expect(fn () => Sahmati::breaches()->extend($breach->fresh(), now()->subDay()))->toThrow(InvalidArgumentException::class);
});

it('masks multibyte text without breaking it', function () {
    $c = new FixCustomer(['name' => 'सहमतिजी']);
    expect(mb_check_encoding($c->masked('name'), 'UTF-8'))->toBeTrue();
});

it('allows dates after 2038 for holds', function () {
    $hold = Sahmati::holds()->add($this->customer, 'legal', 'Long retention law', now()->setDate(2045, 1, 1));
    expect($hold->fresh()->until->year)->toBe(2045);
});

it('keeps lists and erasure working when exports were encrypted with a key that is gone (1.4)', function () {
    $access = Sahmati::requests()->complete(Sahmati::requests()->open($this->customer, 'access', 'session'));

    // APP_KEY changed and the old key is not in APP_PREVIOUS_KEYS.
    Model::encryptUsing(new Encrypter(random_bytes(32), 'aes-256-cbc'));
    try {
        $overview = app(PrivacyCentre::class)->overview($this->customer);
        expect($overview['requests'][0])->toMatchArray(['id' => $access->id, 'downloadable' => false]);
        expect($access->fresh()->response)->toBe(['unreadable' => true, 'export' => 'unreadable']);

        $erasure = Sahmati::requests()->complete(Sahmati::requests()->open($this->customer, 'erasure', 'otp'));
        expect($erasure->fresh()->status)->toBe('completed');
        expect($access->fresh()->response['export'])->toBe('erased');
    } finally {
        Model::encryptUsing(null);
    }
});
