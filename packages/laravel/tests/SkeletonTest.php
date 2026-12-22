<?php

use Illuminate\Support\Facades\Schema;
use Sahmati\Laravel\Facades\Sahmati;

it('registers the service and reports the spec version', function () {
    expect(Sahmati::specVersion())->toBe('0.2.1');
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

it('rejects a malformed rules_commencement, a bad table_prefix and negative day counts', function () {
    config()->set('sahmati.retention.rules_commencement', '13/05/2027');
    config()->set('sahmati.table_prefix', 'sahmati-');
    config()->set('sahmati.retention.inactivity.period_days', -5);
    config()->set('sahmati.purposes.marketing.retention_days', -1);

    expect(Sahmati::validateConfig())->toContain(
        'retention.rules_commencement must be a date like 2027-05-13.',
        'table_prefix may only contain letters, digits and underscores.',
        'retention.inactivity.period_days must be a whole number of days, at least 1.',
        'purposes.marketing.retention_days must be a whole number of days, 0 or more.',
    );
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

it('accepts whole numbers as strings, as env() returns them (re-check 5.2.3)', function () {
    config()->set('sahmati.requests.response_days', '30');
    $this->artisan('sahmati:validate')->assertSuccessful();
});

it('says when the database is behind the package (re-check 4.10)', function () {
    Schema::table('sahmati_processor_notifications', fn ($t) => $t->dropColumn('claimed_until'));
    $this->artisan('sahmati:validate')->expectsOutputToContain('vendor:publish --tag=sahmati-migrations')->assertFailed();
});

it('runs the update migrations again without harm (re-check 4.9)', function () {
    foreach (['0_2', '0_3', '0_4'] as $v) {
        (require __DIR__."/../database/migrations/update_sahmati_tables_{$v}.php.stub")->up();
    }
    $this->artisan('sahmati:validate')->assertSuccessful();
});
