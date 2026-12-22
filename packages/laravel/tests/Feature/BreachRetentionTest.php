<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Sahmati\Laravel\Concerns\HasPersonalData;
use Sahmati\Laravel\Events\BreachReportOverdue;
use Sahmati\Laravel\Events\InactivityNotice;
use Sahmati\Laravel\Events\NoticeDelivered;
use Sahmati\Laravel\Events\PrincipalErased;
use Sahmati\Laravel\Events\RetentionDue;
use Sahmati\Laravel\Exceptions\SahmatiException;
use Sahmati\Laravel\Facades\Sahmati;
use Sahmati\Laravel\Support\PrincipalRef;

class RetentionMember extends Model
{
    use HasPersonalData;

    protected $table = 'members';

    protected $guarded = [];

    protected array $personalData = ['name'];
}

beforeEach(function () {
    Schema::create('members', function (Blueprint $t) {
        $t->id();
        $t->string('name')->nullable();
        $t->timestamps();
    });
    Sahmati::personalData()->model(RetentionMember::class, for: 'member');
    $this->member = RetentionMember::query()->create(['name' => 'Meera']);
    $this->ref = new PrincipalRef('member', (string) $this->member->id);
});

// --- Breach (Rule 7) -------------------------------------------------------

it('needs every Rule 7(1) item in a breach notice (B-3)', function () {
    $breach = Sahmati::breaches()->record(['kind' => 'confidentiality', 'description' => 'Exposed backup']);

    expect(fn () => Sahmati::breaches()->notify($breach, $this->ref, 'email', ['description' => 'x']))
        ->toThrow(SahmatiException::class);

    $n = Sahmati::breaches()->notify($breach, $this->ref, 'email', [
        'description' => 'A backup was exposed on 1 June.',
        'consequences' => 'Your email may receive spam.',
        'mitigation' => 'We removed public access.',
        'safety_steps' => 'Be careful with unexpected emails.',
    ]);
    expect($n->content['contact'])->toBe(config('sahmati.contact'));
});

it('drafts the Board report with items (i)–(vi) (B-4)', function () {
    $breach = Sahmati::breaches()->record(['kind' => 'availability', 'description' => 'Database lost', 'affected_count' => 2]);
    foreach (['email', 'sms'] as $channel) {
        Sahmati::breaches()->notify($breach, $this->ref, $channel, [
            'description' => 'd', 'consequences' => 'c', 'mitigation' => 'm', 'safety_steps' => 's',
        ]);
    }
    Sahmati::breaches()->markReported($breach, ['cause' => 'Disk failure', 'remediation' => 'New backups']);

    $draft = Sahmati::breaches()->reportDraft($breach->fresh());
    expect($draft['ii_facts_and_cause'])->toBe('Disk failure')
        ->and($draft['vi_notifications']['count'])->toBe(2)
        ->and($draft['vi_notifications']['by_channel'])->toBe(['email' => 1, 'sms' => 1]);
});

it('stops reminding once reported, and honours extensions', function () {
    Event::fake([BreachReportOverdue::class]);
    $reported = Sahmati::breaches()->record(['kind' => 'integrity', 'description' => 'Records altered']);
    Sahmati::breaches()->markReported($reported);
    $extended = Sahmati::breaches()->record(['kind' => 'integrity', 'description' => 'Second']);
    Sahmati::breaches()->extend($extended, now()->addDays(10));

    $this->travel(4)->days();
    Sahmati::checkDeadlines();

    Event::assertNotDispatched(BreachReportOverdue::class);
});

// --- Retention (H-3, H-4, H-5) --------------------------------------------

it('erases held data after the hold ends (H-3)', function () {
    Event::fake([PrincipalErased::class]);
    Sahmati::log($this->ref, 'create', 'account', $this->member->personalDataResource());
    Sahmati::requests()->complete(Sahmati::requests()->open($this->ref, 'erasure', 'session'));
    expect($this->member->fresh()->name)->toBe('Meera');           // held

    $this->travel(366)->days();
    $this->artisan('sahmati:retention')->assertSuccessful();

    expect($this->member->fresh()->name)->toBeNull()
        ->and(Sahmati::principals()->state($this->ref)->anonymised_at)->not->toBeNull();
});

it('fires retention.due once after a withdrawal (H-4)', function () {
    Event::fake([RetentionDue::class]);
    Sahmati::notices()->publish(['marketing']);
    Sahmati::consent($this->ref, 'marketing')->grant();
    Sahmati::consent($this->ref, 'marketing')->withdraw();

    Sahmati::retention()->run();
    Event::assertNotDispatched(RetentionDue::class);                // marketing keeps 30 days

    $this->travel(31)->days();
    Sahmati::retention()->run();
    Sahmati::retention()->run();
    Event::assertDispatchedTimes(RetentionDue::class, 1);
});

it('warns 48 hours before inactivity erasure, then erases (H-5)', function () {
    Event::fake([InactivityNotice::class, PrincipalErased::class]);
    config()->set('sahmati.retention.inactivity', ['enabled' => true, 'class' => 'ecommerce', 'period_days' => 1095, 'notice_hours' => 48]);
    $this->travelTo('2027-06-01 00:00:00');
    Sahmati::principals()->touch($this->ref);

    // 1095 days after 2027-06-01 is 2030-05-31.
    $this->travelTo('2030-05-27 00:00:00');                           // 4 days before
    Sahmati::retention()->run();
    Event::assertNotDispatched(InactivityNotice::class);

    $this->travelTo('2030-05-29 12:00:00');                           // 36h before
    Sahmati::retention()->run();
    Event::assertDispatchedTimes(InactivityNotice::class, 1);

    $this->travelTo('2030-05-31 00:00:01');                           // period over, but only 36h since warning
    Sahmati::retention()->run();
    expect($this->member->fresh()->name)->toBe('Meera');

    $this->travelTo('2030-05-31 12:00:01');                           // 48h after warning
    Sahmati::retention()->run();
    expect($this->member->fresh()->name)->toBeNull();
});

it('waits 48 hours after a late warning before erasing (Rule 8(2))', function () {
    config()->set('sahmati.retention.inactivity', ['enabled' => true, 'class' => 'ecommerce', 'period_days' => 1095, 'notice_hours' => 48]);
    $this->travelTo('2027-06-01 00:00:00');
    Sahmati::principals()->touch($this->ref);

    $this->travelTo('2030-06-10 00:00:00');                           // job didn't run until after the period
    Sahmati::retention()->run();
    expect($this->member->fresh()->name)->toBe('Meera');               // warned, not erased

    $this->travelTo('2030-06-12 00:00:01');
    Sahmati::retention()->run();
    expect($this->member->fresh()->name)->toBeNull();
});

it('does not erase if the person comes back after the warning (Rule 8(2))', function () {
    config()->set('sahmati.retention.inactivity', ['enabled' => true, 'class' => 'ecommerce', 'period_days' => 1095, 'notice_hours' => 48]);
    $this->travelTo('2027-06-01 00:00:00');
    Sahmati::principals()->touch($this->ref);
    $this->travelTo('2030-05-30 00:00:00');
    Sahmati::retention()->run();                                      // warned

    Sahmati::principals()->touch($this->ref);                         // logs in
    $this->travelTo('2030-06-02 00:00:00');
    Sahmati::retention()->run();

    expect($this->member->fresh()->name)->toBe('Meera');
});

// --- Re-notice (s.5(2)) -----------------------------------------------------

it('sends a re-notice once per person (RN-1)', function () {
    Event::fake([NoticeDelivered::class]);
    $notice = Sahmati::notices()->publish(['marketing']);
    $sent = [];
    $people = [$this->ref, new PrincipalRef('member', '99')];

    $first = Sahmati::notices()->deliver($notice, $people, 'email', function ($ref) use (&$sent) {
        $sent[] = $ref->id;
    });
    $second = Sahmati::notices()->deliver($notice, $people, 'email', function ($ref) use (&$sent) {
        $sent[] = $ref->id;
    });

    expect($first)->toBe(2)->and($second)->toBe(0)->and($sent)->toHaveCount(2);
    Event::assertDispatchedTimes(NoticeDelivered::class, 2);
});

it('never erases someone whose inactivity warning failed to send (re-check 2.1)', function () {
    config()->set('sahmati.retention.inactivity', ['enabled' => true, 'class' => 'ecommerce', 'period_days' => 1095, 'notice_hours' => 48]);
    $this->travelTo('2027-06-01 00:00:00');
    Sahmati::principals()->touch($this->ref);
    $mailDown = true;
    $sent = 0;
    Event::listen(InactivityNotice::class, function () use (&$mailDown, &$sent) {
        if ($mailDown) {
            throw new RuntimeException('mail is down');
        }
        $sent++;
    });

    $this->travelTo('2030-05-29 12:00:00');
    expect(Sahmati::retention()->run()['inactivity_notices'])->toBe(0);   // reported, not thrown
    $this->travelTo('2030-06-02 00:00:00');                              // well past the period
    Sahmati::retention()->run();
    expect($this->member->fresh()->name)->toBe('Meera')                  // not erased: never warned
        ->and(Sahmati::principals()->state($this->ref)->notified_inactivity_at)->toBeNull();

    $mailDown = false;
    Sahmati::retention()->run();                                         // the warning goes out now
    expect($sent)->toBe(1)->and($this->member->fresh()->name)->toBe('Meera');
    $this->travelTo('2030-06-04 00:00:01');                              // 48h after the real warning
    Sahmati::retention()->run();
    expect($this->member->fresh()->name)->toBeNull();
});
