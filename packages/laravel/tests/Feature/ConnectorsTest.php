<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Sahmati\Laravel\Concerns\HasPersonalData;
use Sahmati\Laravel\Connectors\StorageSource;
use Sahmati\Laravel\Events\ProcessorNotificationFailed;
use Sahmati\Laravel\Facades\Sahmati;
use Sahmati\Laravel\Models\Erasure;
use Sahmati\Laravel\Models\ProcessorNotification;
use Sahmati\Laravel\Processors\Notifier;
use Sahmati\Laravel\Processors\ProcessorNotifier;
use Sahmati\Laravel\Processors\SendProcessorNotification;
use Sahmati\Laravel\Support\PrincipalRef;

class ConnUser extends Model
{
    use HasPersonalData;

    protected $table = 'conn_users';

    protected $guarded = [];

    protected array $personalData = ['name', 'email'];
}

class FakeNotifier implements Notifier
{
    public static array $seen = [];

    public function notify(ProcessorNotification $notification): void
    {
        self::$seen[] = $notification->payload;
    }
}

beforeEach(function () {
    Schema::create('conn_users', function (Blueprint $t) {
        $t->id();
        $t->string('name')->nullable();
        $t->string('email')->nullable();
        $t->timestamps();
    });
    $this->user = ConnUser::query()->create(['name' => 'Asha', 'email' => 'asha@example.test']);
    Sahmati::personalData()->model(ConnUser::class);
    Sahmati::notices()->publish(['marketing']);
    FakeNotifier::$seen = [];
});

// --- Storage (S3 / GCS / Azure via disks) ----------------------------------

it('exports and erases files on a cloud disk', function () {
    Storage::fake('s3');
    Storage::disk('s3')->put('avatars/1.jpg', 'img');
    Storage::disk('s3')->put('uploads/1/a.pdf', 'pdf');
    Storage::disk('s3')->put('uploads/1/sub/b.pdf', 'pdf');
    Storage::disk('s3')->put('uploads/2/other.pdf', 'pdf');   // someone else

    Sahmati::personalData()->storage('files', disk: 's3', paths: ['avatars/{id}.jpg', 'uploads/{id}/']);

    $export = Sahmati::requests()->export($this->user)['personal_data']['files'];
    expect(collect($export)->pluck('path')->sort()->values()->all())
        ->toBe(['avatars/1.jpg', 'uploads/1/a.pdf', 'uploads/1/sub/b.pdf']);

    Sahmati::holds()->add($this->user, 'legal', 'Invoice copy', now()->addYear(), ['disk:s3/uploads/1/a.pdf']);
    Sahmati::requests()->complete(Sahmati::requests()->open($this->user, 'erasure', 'otp'));

    expect(Storage::disk('s3')->exists('avatars/1.jpg'))->toBeFalse()
        ->and(Storage::disk('s3')->exists('uploads/1/sub/b.pdf'))->toBeFalse()
        ->and(Storage::disk('s3')->exists('uploads/1/a.pdf'))->toBeTrue()      // held
        ->and(Storage::disk('s3')->exists('uploads/2/other.pdf'))->toBeTrue(); // not theirs
});

it('cannot be tricked into another folder by the id', function () {
    Storage::fake('s3');
    Storage::disk('s3')->put('uploads/secret.txt', 'x');
    Sahmati::personalData()->storage('files', disk: 's3', paths: ['uploads/{id}.txt']);

    expect(fn () => (new StorageSource('s3', ['uploads/{id}.txt']))->files(new PrincipalRef(ConnUser::class, '../uploads/secret')))
        ->toThrow(InvalidArgumentException::class);
});

it('never matches everyone\'s files for an empty or dot id (re-check 2.5)', function () {
    Storage::fake('s3');
    foreach (['5', '6', '7'] as $id) {
        Storage::disk('s3')->put("uploads/{$id}/a.txt", 'x');
    }
    $source = new StorageSource('s3', ['uploads/{id}/']);

    expect(fn () => new PrincipalRef(ConnUser::class, ''))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $source->files(new PrincipalRef(ConnUser::class, '.')))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $source->files(new PrincipalRef(ConnUser::class, '..')))->toThrow(InvalidArgumentException::class)
        ->and($source->files(new PrincipalRef(ConnUser::class, '6')))->toBe(['uploads/6/a.txt']);
});

// --- HTTP data source -------------------------------------------------------

it('exports from and erases at an HTTP API', function () {
    Http::fake([
        'crm.test/people/1' => Http::sequence()->push(['email' => 'asha@example.test', 'tier' => 'gold'])->push(null, 204),
    ]);
    Sahmati::personalData()->http('crm', export: 'https://crm.test/people/{id}', erase: 'https://crm.test/people/{id}', headers: ['Authorization' => 'Bearer t']);

    expect(Sahmati::requests()->export($this->user)['personal_data']['crm']['tier'])->toBe('gold');

    $req = Sahmati::requests()->complete(Sahmati::requests()->open($this->user, 'erasure', 'otp'));
    expect($req->response['erased'])->toContain('http:crm/1');
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && $r->hasHeader('Authorization', 'Bearer t'));
});

it('fails the erasure if the HTTP API refuses (DS-2)', function () {
    $up = false;
    Http::fake(['crm.test/*' => function () use (&$up) {
        return $up ? Http::response('', 204) : Http::response('nope', 500);
    }]);
    Sahmati::personalData()->http('crm', erase: 'https://crm.test/people/{id}');
    $req = Sahmati::requests()->open($this->user, 'erasure', 'otp');

    expect(fn () => Sahmati::requests()->complete($req))->toThrow(RuntimeException::class);

    // Nothing is rolled back or hidden: what was erased is recorded, the failed source is named,
    // and the request stays open (in progress) with the person still restricted (R-3).
    $fresh = $req->fresh();
    expect($fresh->status)->toBe('in_progress')
        ->and($fresh->progress['sources']['crm']['status'])->toBe('failed')
        ->and(collect($fresh->progress['sources'])->except('crm')->pluck('status')->unique()->all())->toBe(['done'])
        ->and($this->user->fresh()->name)->not->toBe('Asha')
        ->and(Sahmati::principals()->isRestricted($this->user))->toBeTrue();

    // The API recovers: completing again retries only the failed source.
    $up = true;
    $done = Sahmati::requests()->complete($req->id);
    expect($done->status)->toBe('completed')
        ->and($done->response['erased'])->toContain('http:crm/'.$this->user->id)
        ->and(Erasure::query()->count())->toBe(count($done->response['erased']));
});

// --- Processor webhooks -----------------------------------------------------

it('sends a signed webhook on withdrawal and logs delivery', function () {
    Http::fake(['mail.test/*' => Http::response(['ok' => true])]);
    config()->set('sahmati.processors.mailer.notify', ['webhook' => 'https://mail.test/hook', 'secret' => 's3cret']);
    Sahmati::processors()->identifyUsing(fn (PrincipalRef $ref) => ['email' => ConnUser::find($ref->id)?->email]);

    Sahmati::consent($this->user, 'marketing')->grant();
    Sahmati::consent($this->user, 'marketing')->withdraw();

    Http::assertSent(function (HttpRequest $r) {
        $body = $r->body();
        $data = json_decode($body, true);

        return $r->url() === 'https://mail.test/hook'
            && $r->header('X-Sahmati-Signature')[0] === ProcessorNotifier::signature('s3cret', $r->header('X-Sahmati-Timestamp')[0], $body)
            && $data['event'] === 'consent.withdrawn' && $data['purpose'] === 'marketing'
            && $data['identifiers']['email'] === 'asha@example.test';
    });

    $n = ProcessorNotification::query()->sole();
    expect($n->status)->toBe('delivered')->and($n->payload)->not->toHaveKey('identifiers');
});

it('captures identifiers before erasure', function () {
    config()->set('sahmati.processors.mailer.notify', ['class' => FakeNotifier::class]);
    Sahmati::processors()->identifyUsing(fn (PrincipalRef $ref) => ['email' => ConnUser::find($ref->id)?->email]);

    Sahmati::requests()->complete(Sahmati::requests()->open($this->user, 'erasure', 'otp'));

    expect($this->user->fresh()->email)->toBeNull()
        ->and(FakeNotifier::$seen[0]['instruction'])->toBe('erase')
        ->and(FakeNotifier::$seen[0]['identifiers']['email'])->toBe('asha@example.test');
});

it('records failures without breaking the request, and retries', function () {
    Event::fake([ProcessorNotificationFailed::class]);
    Http::fake(['mail.test/*' => Http::sequence()->push('down', 503)->push(['ok' => true])]);
    config()->set('sahmati.processors.mailer.notify', ['webhook' => 'https://mail.test/hook', 'secret' => 's']);

    Sahmati::consent($this->user, 'marketing')->grant();
    Sahmati::consent($this->user, 'marketing')->withdraw();   // no exception reaches the app

    $n = ProcessorNotification::query()->sole();
    expect($n->status)->toBe('failed')->and($n->last_error)->toContain('503');
    Event::assertDispatched(ProcessorNotificationFailed::class);

    $this->artisan('sahmati:processors --retry')->assertSuccessful();
    expect($n->fresh()->status)->toBe('delivered');
});

it('skips processors without a notify setting', function () {
    Sahmati::consent($this->user, 'marketing')->grant();
    Sahmati::consent($this->user, 'marketing')->withdraw();
    expect(ProcessorNotification::query()->count())->toBe(0);
});

it('saves the notification with the withdrawal; a crash before it is queued is sent by --stuck (PN-4)', function () {
    config()->set('sahmati.processors.mailer.notify', ['class' => FakeNotifier::class]);
    Sahmati::consent($this->user, 'marketing')->grant();

    // The process stops after commit, before the send job reaches the queue.
    Bus::fake([SendProcessorNotification::class]);
    Sahmati::consent($this->user, 'marketing')->withdraw();
    $n = ProcessorNotification::query()->sole();
    expect($n->status)->toBe('pending')->and($n->attempts)->toBe(0);

    $this->artisan('sahmati:processors --stuck')->expectsOutputToContain('0 notification(s)')->assertSuccessful();
    $this->travel(16)->minutes();
    $this->artisan('sahmati:processors --stuck')->expectsOutputToContain('1 notification(s)')->assertSuccessful();
    Bus::assertDispatched(SendProcessorNotification::class, fn ($job) => $job->notificationId === $n->id);

    (new SendProcessorNotification($n->id))->handle();   // the worker runs it
    expect($n->fresh()->status)->toBe('delivered')
        ->and(FakeNotifier::$seen[0])->toMatchArray(['event' => 'consent.withdrawn', 'instruction' => 'stop_processing']);
});

it('writes no notification when the withdrawal rolls back (PN-4)', function () {
    config()->set('sahmati.processors.mailer.notify', ['class' => FakeNotifier::class]);
    Sahmati::consent($this->user, 'marketing')->grant();
    try {
        DB::transaction(function () {
            Sahmati::consent($this->user, 'marketing')->withdraw();
            throw new RuntimeException('app failed later in the same transaction');
        });
    } catch (RuntimeException) {
    }
    expect(ProcessorNotification::query()->count())->toBe(0)->and(FakeNotifier::$seen)->toBe([]);
});

// --- Re-check 2.4: webhook delivery ------------------------------------------

it('queues a stuck row once however often the sweep runs, and finds rows whose retry job was lost', function () {
    config()->set('sahmati.processors.mailer.notify', ['class' => FakeNotifier::class]);
    Queue::fake();
    Sahmati::consent($this->user, 'marketing')->grant();
    Sahmati::consent($this->user, 'marketing')->withdraw();   // saved, its job "lost" (fake queue)
    $n = ProcessorNotification::query()->sole();

    $this->travel(20)->minutes();
    expect(Sahmati::processors()->sendStuck())->toBe(1)
        ->and(Sahmati::processors()->sendStuck())->toBe(0)         // a backlog: not queued again
        ->and(Sahmati::processors()->sendStuck())->toBe(0);

    // A failed attempt whose retry job was lost: due an hour ago.
    $n->forceFill(['attempts' => 2, 'next_attempt_at' => now()->subHour()])->save();
    expect(Sahmati::processors()->sendStuck())->toBe(1);
    Queue::assertPushed(SendProcessorNotification::class, 3);
});

it('sends once when two jobs run for one row, and a late failure never undoes a delivery', function () {
    config()->set('sahmati.processors.mailer.notify', ['class' => FakeNotifier::class]);
    Sahmati::consent($this->user, 'marketing')->grant();
    Sahmati::consent($this->user, 'marketing')->withdraw();   // sync queue: sent now
    $n = ProcessorNotification::query()->sole();

    (new SendProcessorNotification($n->id))->handle();          // a duplicate job
    (new SendProcessorNotification($n->id))->failed(new RuntimeException('dup timed out'));

    expect(FakeNotifier::$seen)->toHaveCount(1)
        ->and($n->fresh()->status)->toBe('delivered')
        ->and($n->fresh()->attempts)->toBe(1);
});

it('reads identifiers again for each change, not from an earlier one in the same process', function () {
    config()->set('sahmati.processors.mailer.notify', ['class' => FakeNotifier::class]);
    Sahmati::processors()->identifyUsing(fn (PrincipalRef $ref) => ['email' => ConnUser::find($ref->id)?->email]);

    Sahmati::consent($this->user, 'marketing')->grant();
    Sahmati::consent($this->user, 'marketing')->withdraw();
    $this->user->update(['email' => 'asha.new@example.test']);
    Sahmati::consent($this->user, 'marketing')->grant();
    Sahmati::consent($this->user, 'marketing')->withdraw();

    expect(array_column(array_column(FakeNotifier::$seen, 'identifiers'), 'email'))->toBe(['asha@example.test', 'asha.new@example.test']);
});

it('refuses a second unnamed source on the same table instead of replacing the first (re-check 5.2.1)', function () {
    expect(fn () => Sahmati::personalData()->model(ConnUser::class, 'owner_id'))->toThrow(InvalidArgumentException::class, 'its own name');
    Sahmati::personalData()->model(ConnUser::class, 'owner_id', name: 'conn_users_owned');   // named: fine
});
