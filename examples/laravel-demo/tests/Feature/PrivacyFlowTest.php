<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrivacyFlowTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_signup_records_choices_and_guards_the_newsletter(): void
    {
        $this->get('/')->assertOk()->assertSee('Privacy notice');

        $this->post('/signup', ['name' => 'Asha', 'email' => 'asha@example.test', 'phone' => '9876543210', 'consents' => ['marketing']])
            ->assertRedirect('/privacy');

        $user = User::query()->firstWhere('email', 'asha@example.test');
        $this->assertNotSame('9876543210', $user->getRawOriginal('phone'));   // encrypted at rest
        $this->assertTrue($user->hasConsent('marketing'));
        $this->assertFalse($user->hasConsent('analytics'));

        $this->get('/privacy')->assertOk()->assertSee('3210')->assertDontSee('9876543210');
        $this->get('/newsletter')->assertOk();

        $this->post('/privacy/consents/marketing', ['action' => 'withdraw'])->assertRedirect();
        $this->get('/newsletter')->assertForbidden();
    }

    public function test_access_export_and_erasure_with_hold(): void
    {
        $this->post('/signup', ['name' => 'Ravi', 'email' => 'ravi@example.test']);
        $user = User::query()->firstWhere('email', 'ravi@example.test');

        $this->post('/privacy/requests', ['type' => 'access']);
        $access = \Sahmati\Laravel\Models\DataRequest::query()->where('type', 'access')->first();
        $this->get("/privacy/requests/{$access->id}/download")->assertOk()->assertSee('ravi@example.test');

        $this->post('/privacy/requests', ['type' => 'erasure']);
        $erasure = \Sahmati\Laravel\Models\DataRequest::query()->where('type', 'erasure')->first();
        $this->post("/admin/requests/{$erasure->id}/complete")->assertRedirect();

        // The sign-up log puts the account under the Rule 8(3) one-year hold.
        $this->assertSame('Ravi', $user->fresh()->name);
        $this->get('/admin')->assertSee('Kept under hold');

        $this->travel(366)->days();
        $this->artisan('sahmati:retention')->assertSuccessful();
        $this->assertSame('Erased user', $user->fresh()->name);
    }

    public function test_child_cannot_consent_without_guardian(): void
    {
        $this->post('/signup', ['name' => 'Kid', 'email' => 'kid@example.test', 'is_child' => 1]);
        $this->post('/privacy/consents/marketing', ['action' => 'grant'])->assertSessionHas('error');
    }

    public function test_breach_is_recorded_with_deadline(): void
    {
        $this->post('/admin/breaches', ['kind' => 'confidentiality', 'description' => 'Test leak'])->assertRedirect();
        $this->get('/admin')->assertSee('Test leak');
    }
}
