<?php

// What the package stores and returns must match the entity schemas in spec/schemas,
// in their JSON form (toArray), the same check the Node package runs.

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use Sahmati\Laravel\Facades\Sahmati;
use Sahmati\Laravel\Support\PrincipalRef;

function specValidator(): Validator
{
    $validator = new Validator;
    $dir = __DIR__.'/../../../../spec/schemas';
    foreach (glob($dir.'/*.json') as $file) {
        $schema = json_decode((string) file_get_contents($file));
        $validator->resolver()->registerRaw($schema, $schema->{'$id'});
    }

    return $validator;
}

function expectSchema(string $schema, mixed $value): void
{
    $data = json_decode((string) json_encode($value));
    $result = specValidator()->validate($data, 'https://sahmati.dev/spec/0.2/'.$schema);
    $errors = $result->isValid() ? [] : (new ErrorFormatter)->format($result->error(), false);

    expect($errors)->toBe([], $schema.': '.json_encode($value));
}

it('stores records that match spec/schemas', function () {
    foreach (config('sahmati.purposes') as $key => $purpose) {
        expectSchema('purpose.schema.json', ['key' => $key] + $purpose);
    }

    $notice = Sahmati::notices()->publish(['marketing']);
    expectSchema('notice.schema.json', $notice->toArray());

    $user = new PrincipalRef('user', '7');
    expectSchema('consent-record.schema.json', Sahmati::consents()->grant($user, 'marketing', ['source' => 'signup', 'ip' => '203.0.113.9', 'user_agent' => 'test'])->toArray());
    expectSchema('consent-record.schema.json', Sahmati::consents()->deny(new PrincipalRef('user', '8'), 'marketing')->toArray());
    expectSchema('consent-record.schema.json', Sahmati::consents()->withdraw($user, 'marketing')?->toArray());
    foreach (Sahmati::consents()->history($user) as $record) {
        expectSchema('consent-record.schema.json', $record->toArray());
    }

    $access = Sahmati::requests()->open($user, 'access', identityMethod: 'session');
    expectSchema('data-request.schema.json', $access->fresh()->toArray());
    expectSchema('data-request.schema.json', Sahmati::requests()->complete($access)->fresh()->toArray());
    $grievance = Sahmati::requests()->open($user, 'grievance', identityMethod: 'session');
    expectSchema('data-request.schema.json', Sahmati::requests()->reject($grievance, 'frivolous', 'Not a grievance')->fresh()->toArray());

    $breach = Sahmati::breaches()->record(['kind' => 'confidentiality', 'description' => 'Public bucket', 'data_items' => ['email'], 'affected_count' => 3]);
    expectSchema('breach.schema.json', $breach->fresh()->toArray());
    expectSchema('breach.schema.json', Sahmati::breaches()->markInitialNotice($breach)->fresh()->toArray());
    expectSchema('breach.schema.json', Sahmati::breaches()->markReported($breach, ['cause' => 'Misconfiguration', 'remediation' => 'Locked down'])->fresh()->toArray());
    expectSchema('breach.schema.json', Sahmati::breaches()->close($breach)->fresh()->toArray());
});
