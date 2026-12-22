<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Sahmati\Laravel\Concerns\HasConsents;
use Sahmati\Laravel\Concerns\HasPersonalData;
use Sahmati\Laravel\Exceptions\SahmatiException;
use Sahmati\Laravel\Facades\Sahmati;
use Sahmati\Laravel\Models\Breach;
use Sahmati\Laravel\Models\Consent;
use Sahmati\Laravel\Models\DataRequest;

class UiUser extends Authenticatable
{
    use HasConsents, HasPersonalData;

    protected $table = 'ui_users';

    protected $guarded = [];

    protected array $personalData = ['name', 'email'];
}

beforeEach(function () {
    Schema::create('ui_users', function (Blueprint $t) {
        $t->id();
        $t->string('name')->nullable();
        $t->string('email')->nullable();
        $t->boolean('is_staff')->default(false);
        $t->timestamps();
    });
    config()->set('sahmati.ui.api_middleware', ['api', 'auth']);
    config()->set('sahmati.ui.banner_purposes', ['marketing']);
    Route::get('/login', fn () => 'login')->name('login');
    Route::sahmati();
    Route::sahmatiApi();
    app('router')->getRoutes()->refreshNameLookups();

    Sahmati::personalData()->model(UiUser::class);
    Sahmati::notices()->publish(['marketing', 'ads_tracking']);
    $this->user = UiUser::query()->create(['name' => 'Asha', 'email' => 'asha@example.test']);
    $this->other = UiUser::query()->create(['name' => 'Ravi', 'email' => 'ravi@example.test']);
});

it('shows the privacy centre and toggles consent', function () {
    $this->actingAs($this->user)->get('/privacy')->assertOk()->assertSee('Your privacy')->assertSee('Turn on');

    $this->post('/privacy/consents/marketing', ['action' => 'grant'])->assertRedirect();
    expect($this->user->hasConsent('marketing'))->toBeTrue()
        ->and($this->user->consentHistory()->last()->source)->toBe('privacy_centre');

    $this->post('/privacy/consents/marketing', ['action' => 'withdraw']);
    expect($this->user->hasConsent('marketing'))->toBeFalse();
    $this->get('/privacy')->assertSee('Withdrew');
});

it('requires sign-in and refuses unknown purposes', function () {
    $this->get('/privacy')->assertRedirect();
    $this->actingAs($this->user)->post('/privacy/consents/account', ['action' => 'grant'])->assertNotFound();
});

it('answers access requests at once and only lets the owner download', function () {
    $this->actingAs($this->user)->post('/privacy/requests', ['type' => 'access'])->assertRedirect();
    $req = DataRequest::query()->where('type', 'access')->firstOrFail();

    $this->get("/privacy/requests/{$req->id}/download")->assertOk()->assertSee('asha@example.test');
    $this->actingAs($this->other)->get("/privacy/requests/{$req->id}/download")->assertNotFound();
});

it('shows the public notice', function () {
    $this->get('/privacy/notice')->assertOk()->assertSee('Version 1');
});

it('keeps the staff console closed until the gate is defined', function () {
    $this->actingAs($this->user)->get('/privacy-admin')->assertForbidden();

    Gate::define('sahmati.admin', fn ($u) => $u->is_staff);
    $staff = UiUser::query()->create(['name' => 'Staff', 'is_staff' => true]);
    $this->actingAs($staff)->get('/privacy-admin')->assertOk()->assertSee('overdue');
    $this->get('/privacy-admin/processors')->assertOk()->assertSee('Processor notifications');
});

it('lets staff complete and reject requests and record breaches', function () {
    Gate::define('sahmati.admin', fn () => true);
    $erase = Sahmati::requests()->open($this->user, 'erasure', 'otp');
    $grievance = Sahmati::requests()->open($this->user, 'grievance', 'session');

    $this->actingAs($this->other)->get("/privacy-admin/requests/{$erase->id}")->assertOk()->assertSee('Erasure request');
    $this->post("/privacy-admin/requests/{$erase->id}/complete")->assertRedirect();
    expect($this->user->fresh()->name)->toBeNull();

    $this->post("/privacy-admin/requests/{$grievance->id}/reject", ['reason' => 'frivolous', 'note' => 'n'])->assertRedirect();
    expect($grievance->fresh()->status)->toBe('rejected');
    $this->post("/privacy-admin/requests/{$grievance->id}/reject", ['reason' => 'other'])->assertSessionHas('sahmati.error');

    $this->post('/privacy-admin/breaches', ['kind' => 'confidentiality', 'description' => 'Leaked CSV'])->assertRedirect();
    $breach = Breach::query()->firstOrFail();
    $this->get("/privacy-admin/breaches/{$breach->id}")->assertOk()->assertSee('Leaked CSV');
    $this->post("/privacy-admin/breaches/{$breach->id}", ['action' => 'report', 'cause' => 'Misconfigured bucket'])->assertRedirect();
    expect($breach->fresh()->status)->toBe('reported');
});

it('records banner choices for visitors with equal accept and reject', function () {
    $html = Blade::render('<x-sahmati::banner />');
    expect($html)->toContain('value="accept"')->toContain('value="reject"');

    $this->post('/privacy/banner', ['choice' => 'reject'])->assertRedirect()->assertCookie('sahmati_banner');
    expect(Consent::query()->where('principal_type', 'visitor')->value('action'))->toBe('deny');
});

it('renders the consent form with nothing pre-ticked and records choices', function () {
    $html = Blade::render('<form><x-sahmati::consent-form :purposes="[\'marketing\']" /></form>');
    expect($html)->toContain('name="sahmati_consents[]"')->not->toContain('checked');

    $request = request();
    Sahmati::ui()->recordChoices($this->user, ['marketing'], [], $request);
    expect($this->user->consent('marketing')->state())->toBe('denied');
});

it('serves the JSON API with the same rules', function () {
    $this->actingAs($this->user)->getJson('/api/privacy')->assertOk()
        ->assertJsonPath('consents.0.purpose', 'marketing')->assertJsonPath('consents.0.allowed', false);

    $this->postJson('/api/privacy/consents/marketing', ['action' => 'grant'])->assertOk()->assertJsonPath('consents.0.allowed', true);

    $res = $this->postJson('/api/privacy/requests', ['type' => 'access'])->assertCreated();
    $this->getJson('/api/privacy/requests/'.$res->json('id'))->assertOk()->assertJsonPath('response.export.personal_data.ui_users.0.email', 'asha@example.test');
    $this->actingAs($this->other)->getJson('/api/privacy/requests/'.$res->json('id'))->assertNotFound();

    $this->getJson('/api/privacy/notice/marketing')->assertOk()->assertJsonPath('version', 1);
});

it('returns the error code when consent is not allowed', function () {
    Sahmati::principals()->markChild($this->user);
    $this->actingAs($this->user)->postJson('/api/privacy/consents/marketing', ['action' => 'grant'])
        ->assertStatus(422)->assertJsonPath('error', 'CHILD_NEEDS_GUARDIAN');
});

it('serves the banner API to guests with a visitor cookie (spec/http.md)', function () {
    $this->withoutMiddleware(ValidateCsrfToken::class);

    $this->getJson('/api/privacy/banner')->assertOk()
        ->assertJsonPath('decided', false)
        ->assertJsonPath('purposes.0.purpose', 'marketing')
        ->assertJsonPath('purposes.0.state', 'none');

    $res = $this->postJson('/api/privacy/banner', ['choice' => 'custom', 'purposes' => ['marketing', 'not-offered']])
        ->assertOk()->assertJsonPath('decided', true)->assertJsonPath('purposes.0.state', 'granted');
    $visitor = $res->getCookie('sahmati_visitor')?->getValue();
    expect($visitor)->not->toBeNull();

    $this->withCredentials()->withCookie('sahmati_visitor', $visitor)
        ->postJson('/api/privacy/banner', ['choice' => 'reject'])->assertJsonPath('purposes.0.state', 'withdrawn'); // C-10
    expect(Sahmati::consents()->state(['type' => 'visitor', 'id' => $visitor], 'marketing'))->toBe('withdrawn');

    $this->postJson('/api/privacy/banner', ['choice' => 'maybe'])->assertStatus(422);
});

it('uses the signed-in person for the banner API', function () {
    $this->withoutMiddleware(ValidateCsrfToken::class);
    $this->actingAs($this->user)->postJson('/api/privacy/banner', ['choice' => 'accept'])->assertOk();
    expect($this->user->hasConsent('marketing'))->toBeTrue();
});

it('marks API answers as not cacheable (personal data)', function () {
    expect($this->getJson('/api/privacy/banner')->headers->get('Cache-Control'))->toContain('no-store');
    expect($this->actingAs($this->user)->getJson('/api/privacy')->headers->get('Cache-Control'))->toContain('no-store');
});

it('records the notice the person was shown (review 2.9)', function () {
    $shown = Sahmati::notices()->current('marketing');
    Sahmati::notices()->publish(['marketing']);   // a newer version appears meanwhile
    $this->actingAs($this->user)->postJson('/api/privacy/consents/marketing', ['action' => 'grant', 'notice_id' => $shown->id])->assertOk();
    expect(Consent::query()->sole()->notice_id)->toBe($shown->id);
    $this->postJson('/api/privacy/consents/marketing', ['action' => 'grant', 'notice_id' => 'x'])->assertUnprocessable();
    $other = Sahmati::notices()->publish(['ads_tracking']);
    $this->postJson('/api/privacy/consents/marketing', ['action' => 'grant', 'notice_id' => $other->id])
        ->assertUnprocessable()->assertJsonPath('error', 'NO_PUBLISHED_NOTICE');
    $this->postJson('/api/privacy/banner', ['choice' => 'accept', 'notice_ids' => ['marketing' => $shown->id]])->assertOk();
});

it('gives visitors a random UUID and ignores old ULID cookies (review 2.17)', function () {
    $res = $this->withCookie('sahmati_visitor', (string) Str::ulid())->getJson('/api/privacy/banner')->assertOk();
    expect($res->getCookie('sahmati_visitor')->getValue())->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/');
});

it('saves banner choices all or nothing (review 2.18)', function () {
    config()->set('sahmati.ui.banner_purposes', ['marketing', 'ads_tracking']);
    config()->set('sahmati.purposes.marketing.child_exemption', 'Fourth Schedule, Part B, item 1');
    Sahmati::principals()->markChild($this->user);   // marketing may be granted; ads_tracking is child-blocked
    $this->actingAs($this->user)->postJson('/api/privacy/banner', ['choice' => 'accept'])
        ->assertUnprocessable()->assertJsonPath('error', 'CHILD_BLOCKED_PURPOSE');
    expect(Consent::query()->count())->toBe(0);
});

it('caps open requests and rate-limits consent changes (review 2.15, 2.16, 2.19)', function () {
    config()->set('sahmati.requests.max_open', 1);
    $this->actingAs($this->user)->postJson('/api/privacy/requests', ['type' => 'grievance'])->assertCreated();
    $this->postJson('/api/privacy/requests', ['type' => 'grievance'])->assertUnprocessable()->assertJsonPath('error', 'TOO_MANY_OPEN_REQUESTS');
});

it('throttles consent changes with the configured limiter', function () {
    config()->set('sahmati.ui.throttle.consents', 'throttle:1,1');
    Route::sahmatiApi();
    app('router')->getRoutes()->refreshNameLookups();
    $this->actingAs($this->user)->postJson('/api/privacy/consents/marketing', ['action' => 'grant'])->assertOk();
    $this->postJson('/api/privacy/consents/marketing', ['action' => 'withdraw'])->assertStatus(429);
});

it('counts each rate-limit bucket separately (re-check 2.6)', function () {
    config()->set('sahmati.ui.throttle.reads', 30);
    for ($i = 0; $i < 30; $i++) {
        $this->getJson('/api/privacy/banner')->assertOk();
    }
    $this->getJson('/api/privacy/banner')->assertStatus(429);              // reads used up...
    $this->postJson('/api/privacy/banner', ['choice' => 'reject'])->assertOk();   // ...saving still works
});

it('keeps rate limits when an older config has no throttle key (re-check 2.6)', function () {
    config()->set('sahmati.ui', array_diff_key(config('sahmati.ui'), ['throttle' => true]));
    Route::sahmati();
    Route::sahmatiApi();
    app('router')->getRoutes()->refreshNameLookups();

    expect(app('router')->getRoutes()->getByName('sahmati.requests.store')->gatherMiddleware())->toContain('throttle:sahmati-requests')
        ->and(app('router')->getRoutes()->getByName('sahmati.api.banner.store')->gatherMiddleware())->toContain('throttle:sahmati-banner');
});

// --- Re-check phase 5 --------------------------------------------------------

it('never serves an export past requests.export_days, even if the retention job never ran (S1)', function () {
    $this->actingAs($this->user)->post('/privacy/requests', ['type' => 'access']);
    $req = DataRequest::query()->sole();
    $this->get("/privacy/requests/{$req->id}/download")->assertOk();

    $this->travel(31)->days();
    $this->get("/privacy/requests/{$req->id}/download")->assertNotFound();
});

it('caps how many requests one person opens in a day (S2)', function () {
    config()->set('sahmati.requests.max_per_day', 3);
    foreach (range(1, 3) as $i) {
        Sahmati::requests()->open($this->user, 'access', 'session');
        Sahmati::requests()->complete(DataRequest::query()->latest('id')->first());
    }
    expect(fn () => Sahmati::requests()->open($this->user, 'access', 'session'))
        ->toThrow(SahmatiException::class);
    $this->travel(25)->hours();
    expect(Sahmati::requests()->open($this->user, 'access', 'session'))->not->toBeNull();
});

it('does not store the same banner answer again (S3)', function () {
    foreach (range(1, 5) as $i) {
        $this->actingAs($this->user)->postJson('/api/privacy/banner', ['choice' => 'reject'])->assertOk();
    }
    expect(Consent::query()->where('principal_id', (string) $this->user->id)->count())
        ->toBe(count(Sahmati::ui()->bannerPurposes()));
});

it('lets an app record its own sign-up choices without a 404 (5.2.4), and refuses nested purposes with 422 (L9)', function () {
    config()->set('sahmati.purposes.newsletter', ['basis' => 'consent', 'name' => 'Newsletter', 'description' => 'Monthly news', 'data_items' => ['email']]);
    Sahmati::notices()->publish(['newsletter']);
    Sahmati::ui()->recordChoices($this->user, ['newsletter'], ['newsletter'], request());
    expect(Sahmati::consent($this->user, 'newsletter')->state())->toBe('granted');

    $this->actingAs($this->user)->post('/privacy/banner', ['choice' => 'custom', 'purposes' => [['x']]])
        ->assertSessionHasErrors('purposes.0');
});
