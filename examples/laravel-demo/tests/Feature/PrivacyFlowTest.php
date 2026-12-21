<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Sahmati\Laravel\Models\Breach;
use Sahmati\Laravel\Models\DataRequest;
use Tests\TestCase;

class PrivacyFlowTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_signup_with_consent_component_and_guarded_route(): void
    {
        $this->get('/')->assertOk()->assertSee('sahmati_consents[]', false);

        $this->post('/signup', ['name' => 'Asha', 'email' => 'asha@example.test', 'phone' => '9876543210', 'sahmati_consents' => ['marketing']])
            ->assertRedirect('/privacy');

        $user = User::query()->firstWhere('email', 'asha@example.test');
        $this->assertNotSame('9876543210', $user->getRawOriginal('phone'));   // encrypted at rest
        $this->assertTrue($user->hasConsent('marketing'));
        $this->assertSame('denied', $user->consent('analytics')->state());

        $this->get('/privacy')->assertOk()->assertSee('Your privacy');
        $this->get('/newsletter')->assertOk();

        $this->post('/privacy/consents/marketing', ['action' => 'withdraw'])->assertRedirect();
        $this->get('/newsletter')->assertForbidden();
    }

    public function test_access_download_and_erasure_with_hold_from_staff_console(): void
    {
        $this->post('/signup', ['name' => 'Ravi', 'email' => 'ravi@example.test']);
        $user = User::query()->firstWhere('email', 'ravi@example.test');

        $this->post('/privacy/requests', ['type' => 'access']);
        $access = DataRequest::query()->where('type', 'access')->firstOrFail();
        $this->get("/privacy/requests/{$access->id}/download")->assertOk()->assertSee('ravi@example.test');

        $this->post('/privacy/requests', ['type' => 'erasure']);
        $erasure = DataRequest::query()->where('type', 'erasure')->firstOrFail();
        $this->get('/privacy-admin')->assertOk()->assertSee('Erasure');
        $this->post("/privacy-admin/requests/{$erasure->id}/complete")->assertRedirect();

        // The sign-up log keeps the account under the Rule 8(3) one-year hold.
        $this->assertSame('Ravi', $user->fresh()->name);
        $this->get("/privacy-admin/requests/{$erasure->id}")->assertSee('Kept under hold');

        $this->travel(366)->days();
        $this->artisan('sahmati:retention')->assertSuccessful();
        $this->assertSame('Erased user', $user->fresh()->name);
    }

    public function test_child_cannot_consent_without_guardian(): void
    {
        $this->post('/signup', ['name' => 'Kid', 'email' => 'kid@example.test', 'is_child' => 1]);
        $this->post('/privacy/consents/marketing', ['action' => 'grant'])->assertSessionHas('sahmati.error');
    }

    public function test_breach_is_recorded_in_staff_console(): void
    {
        $this->post('/signup', ['name' => 'Staff', 'email' => 'staff@example.test']);
        $this->post('/privacy-admin/breaches', ['kind' => 'confidentiality', 'description' => 'Test leak'])->assertRedirect();
        $this->get('/privacy-admin/breaches/'.Breach::query()->value('id'))->assertSee('Test leak');
    }

    public function test_banner_and_api(): void
    {
        $this->get('/')->assertSee('value="reject"', false);
        $this->post('/signup', ['name' => 'Api', 'email' => 'api@example.test']);
        $this->getJson('/api/privacy')->assertOk()->assertJsonPath('principal.type', User::class);
    }
}
