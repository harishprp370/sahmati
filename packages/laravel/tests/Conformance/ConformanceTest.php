<?php

use Illuminate\Support\Carbon;
use Sahmati\Laravel\Tests\Conformance\Runner;
use Sahmati\Laravel\Tests\TestCase;

/*
 | Runs every case in spec/conformance/cases against this package.
 | Cases that need features from later milestones are skipped with the missing ops listed.
 */

dataset('conformance', function () {
    $cases = [];
    foreach (glob(__DIR__.'/../../../../spec/conformance/cases/*.json') as $file) {
        $case = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $cases[$case['id'].': '.$case['title']] = [$case];
    }
    ksort($cases);

    return $cases;
});

beforeEach(function () {
    Carbon::setTestNow();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('passes', function (array $case) {
    if ($missing = Runner::unsupportedOps($case)) {
        $this->markTestSkipped('Needs later milestone: '.implode(', ', $missing));
    }

    config()->set('sahmati', array_replace_recursive(
        require __DIR__.'/../../config/sahmati.php',
        TestCase::specBaseConfig(),
        $case['config'] ?? [],
    ));

    (new Runner)->run($case);
})->with('conformance');
