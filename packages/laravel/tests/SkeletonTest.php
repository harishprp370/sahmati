<?php

use Illuminate\Support\Facades\Schema;
use Sahmati\Laravel\Facades\Sahmati;

it('registers the service and reports the spec version', function () {
    expect(Sahmati::specVersion())->toBe('0.1.0');
});

it('creates every sahmati table', function (string $table) {
    expect(Schema::hasTable('sahmati_'.$table))->toBeTrue();
})->with([
    'purposes', 'notices', 'consents', 'principal_states', 'guardians', 'nominees', 'data_requests',
    'holds', 'processing_logs', 'sharing_logs', 'breaches', 'breach_notifications', 'notice_deliveries',
]);

it('accepts the spec base config', function () {
    expect(Sahmati::validateConfig())->toBe([]);
});

it('rejects a response period over 90 days (R-1)', function () {
    config()->set('sahmati.requests.response_days', 120);

    expect(Sahmati::validateConfig())
        ->toContain('requests.response_days must be between 1 and 90 (R-1, Rule 14(3)).');
});

it('rejects a legitimate-use purpose without a reason (P-1)', function () {
    config()->set('sahmati.purposes.account.legitimate_use', null);

    expect(Sahmati::validateConfig())->not->toBe([]);
});

it('validates from the command line', function () {
    $this->artisan('sahmati:validate')->assertSuccessful();
});

it('fails the command when contact is missing', function () {
    config()->set('sahmati.contact', null);

    $this->artisan('sahmati:validate')->assertFailed();
});

it('runs the install command', function () {
    $this->artisan('sahmati:install')->assertSuccessful();
});
