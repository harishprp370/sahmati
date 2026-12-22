<?php

namespace Sahmati\Laravel\Tests\Conformance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\SkippedWithMessageException;
use Sahmati\Laravel\Events\SahmatiEvent;
use Sahmati\Laravel\Exceptions\SahmatiException;
use Sahmati\Laravel\Facades\Sahmati;
use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Runs one spec/conformance case against the Laravel package.
 * Format: spec/conformance/README.md
 */
class Runner
{
    /** Ops implemented so far. Cases using other ops are skipped. */
    public const SUPPORTED = [
        'clock.set', 'clock.advance', 'principal.set', 'principal.touch', 'data.add', 'notice.publish',
        'consent.grant', 'consent.deny', 'consent.withdraw', 'consent.has', 'consent.state',
        'guardian.add', 'config.validate',
        'request.open', 'request.complete', 'request.reject', 'log.process', 'hold.add', 'hold.release', 'jobs.deadlines', 'jobs.retention', 'breach.record', 'breach.report', 'breach.close',
    ];

    /** @var list<SahmatiEvent> */
    private array $captured = [];

    private array $saved = [];

    /** The spec's test data source (README): resources added with data.add, by "type:id". @var array<string, list<string>> */
    private array $records = [];

    public function __construct()
    {
        // Laravel matches listeners by class or interface, not parent class, so listen to all.
        Event::listen('*', function (string $name, array $payload) {
            if (($payload[0] ?? null) instanceof SahmatiEvent) {
                $this->captured[] = $payload[0];
            }
        });

        Sahmati::personalData()->handler(
            'records',
            export: fn (PrincipalRef $ref) => $this->records["{$ref->type}:{$ref->id}"] ?? [],
            erase: function (PrincipalRef $ref, \Closure $skip) {
                $key = "{$ref->type}:{$ref->id}";
                $out = [];
                foreach ($this->records[$key] ?? [] as $resource) {
                    if (! $skip($resource)) {
                        $out[] = $resource;
                    }
                }
                $this->records[$key] = array_values(array_diff($this->records[$key] ?? [], $out));

                return $out;
            },
            for: 'user',
        );
    }

    public static function unsupportedOps(array $case): array
    {
        return array_values(array_diff(array_unique(array_column($case['steps'], 'op')), self::SUPPORTED));
    }

    public function run(array $case): void
    {
        foreach ($case['steps'] as $i => $step) {
            $this->captured = [];
            $result = $this->execute($step['op'], $this->resolve($step['args'] ?? []));

            if (isset($step['save'])) {
                $this->saved[$step['save']] = $result['data'] ?? [];
            }
            if (array_key_exists('expect', $step)) {
                $this->check($this->resolve($step['expect']), $result, "{$case['id']} step {$i} ({$step['op']})");
            }
        }
    }

    private function execute(string $op, array $a): array
    {
        try {
            $data = match ($op) {
                'clock.set' => Carbon::setTestNow(Carbon::parse($a['at'])),
                'clock.advance' => Carbon::setTestNow(now()->addHours($a['hours'] ?? 0)->addDays($a['days'] ?? 0)),
                'principal.set' => Sahmati::principals()->set($this->ref($a['principal']), array_intersect_key($a, array_flip(['is_child', 'last_activity_at'])))->toArray(),
                'principal.touch' => Sahmati::principals()->touch($this->ref($a['principal']))->toArray(),
                'data.add' => $this->addRecord($this->ref($a['principal']), $a['resource']),
                'notice.publish' => Sahmati::notices()->publish($a['purpose_keys'], $a['overrides'] ?? [])->toArray(),
                'consent.grant' => Sahmati::consents()->grant($this->ref($a['principal']), $a['purpose'], $this->options($a))->toArray(),
                'consent.deny' => Sahmati::consents()->deny($this->ref($a['principal']), $a['purpose'], $this->options($a))->toArray(),
                'consent.withdraw' => Sahmati::consents()->withdraw($this->ref($a['principal']), $a['purpose'])?->toArray(),
                'consent.has' => ['value' => Sahmati::consents()->has($this->ref($a['principal']), $a['purpose'])],
                'consent.state' => ['value' => Sahmati::consents()->state($this->ref($a['principal']), $a['purpose'])],
                'guardian.add' => Sahmati::principals()->addGuardian(
                    $this->ref($a['principal']), $this->ref($a['guardian']), $a['kind'], $a['verification_method'], (bool) ($a['verified'] ?? false),
                )->toArray(),
                'request.open' => Sahmati::requests()->open($this->ref($a['principal']), $a['type'], $a['identity_method'], $a['details'] ?? [])->toArray(),
                'request.complete' => Sahmati::requests()->complete($a['request'])->toArray(),
                'request.reject' => Sahmati::requests()->reject($a['request'], $a['reason'] ?? null)->toArray(),
                'log.process' => Sahmati::log($this->ref($a['principal']), $a['action'], $a['purpose'] ?? null, $a['resource'] ?? null)->toArray(),
                'hold.add' => Sahmati::holds()->add($this->ref($a['principal']), $a['kind'], $a['law_ref'] ?? null, isset($a['until']) ? Carbon::parse($a['until']) : null)->toArray(),
                'hold.release' => Sahmati::holds()->release($a['hold'])->toArray(),
                'jobs.deadlines' => Sahmati::checkDeadlines(),
                'jobs.retention' => Sahmati::retention()->run(),
                'breach.record' => Sahmati::breaches()->record($a)->toArray(),
                'breach.report' => Sahmati::breaches()->markReported($a['breach'])->toArray(),
                'breach.close' => Sahmati::breaches()->close($a['breach'])->toArray(),
                'config.validate' => Sahmati::validateConfig() === []
                    ? null
                    : throw SahmatiException::make(SahmatiException::INVALID_CONFIG, implode(' ', Sahmati::validateConfig())),
            };
        } catch (SahmatiException $e) {
            return ['ok' => false, 'error' => $e->errorCode, 'events' => $this->events()];
        }

        $result = ['ok' => true, 'data' => $data, 'events' => $this->events()];
        if (str_starts_with($op, 'consent.') && ! in_array($op, ['consent.has', 'consent.state'], true)) {
            $result['record'] = $data;
        }
        if (str_starts_with($op, 'breach.')) {
            $result['breach'] = $data;
        }
        if (str_starts_with($op, 'request.')) {
            $result['request'] = $data;
            $result['holds'] = $data['response']['holds'] ?? [];
        }
        if (in_array($op, ['consent.has', 'consent.state'], true)) {
            $result['value'] = $data['value'];
        }

        return $result;
    }

    private function check(array $expect, array $actual, string $where): void
    {
        foreach ($expect as $key => $want) {
            match ($key) {
                'ok' => Assert::assertSame($want, $actual['ok'], "{$where}: ok"),
                'error' => Assert::assertSame($want, $actual['error'] ?? null, "{$where}: error"),
                'value' => Assert::assertSame($want, $actual['value'] ?? null, "{$where}: value"),
                'events' => $this->checkEvents($want, $actual['events'], $where),
                'breach' => $this->partial($want, $actual['breach'] ?? [], "{$where}: breach"),
                'request' => $this->partial($want, $actual['request'] ?? [], "{$where}: request"),
                'holds' => $this->partialList($want, $actual['holds'] ?? [], "{$where}: holds"),
                'record' => $want === null
                    ? Assert::assertNull($actual['record'] ?? null, "{$where}: record should be null")
                    : $this->partial($want, $actual['record'] ?? [], "{$where}: record"),
                default => throw new SkippedWithMessageException("{$where}: expectation '{$key}' not supported yet"),
            };
        }
    }

    private function checkEvents(array $want, array $actual, string $where): void
    {
        Assert::assertCount(count($want), $actual, "{$where}: events ".json_encode(array_column($actual, 'event')));
        foreach ($want as $i => $w) {
            is_string($w)
                ? Assert::assertSame($w, $actual[$i]['event'], "{$where}: event {$i}")
                : $this->partial($w, $actual[$i], "{$where}: event {$i}");
        }
    }

    private function partial(array $want, array $actual, string $where): void
    {
        foreach ($want as $k => $v) {
            Assert::assertArrayHasKey($k, $actual, "{$where}: missing '{$k}'");
            match (true) {
                is_array($v) && ! array_is_list($v) => $this->partial($v, $actual[$k], "{$where}.{$k}"),
                is_array($v) && $v !== [] && is_array($v[0]) => $this->partialList($v, $actual[$k], "{$where}.{$k}"),
                default => Assert::assertEquals($v, $actual[$k], "{$where}.{$k}"),
            };
        }
    }

    /** Lists of objects: same length, each item a partial match. */
    private function partialList(array $want, array $actual, string $where): void
    {
        Assert::assertCount(count($want), $actual, "{$where}: count");
        foreach ($want as $i => $w) {
            $this->partial($w, $actual[$i], "{$where}[{$i}]");
        }
    }

    private function addRecord(PrincipalRef $ref, string $resource): null
    {
        $this->records["{$ref->type}:{$ref->id}"][] = $resource;

        return null;
    }

    private function events(): array
    {
        return array_map(fn (SahmatiEvent $e) => $e->toArray(), $this->captured);
    }

    private function options(array $a): array
    {
        return array_intersect_key($a, array_flip(['actor', 'actor_ref', 'notice_id', 'source']));
    }

    private function ref(string|array $p): PrincipalRef
    {
        return is_string($p) ? new PrincipalRef('user', $p) : PrincipalRef::from($p);
    }

    /** Replace "$name.field" strings with saved values. */
    private function resolve(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($v) => $this->resolve($v), $value);
        }
        if (is_string($value) && preg_match('/^\$(\w+)\.(\w+)$/', $value, $m)) {
            return $this->saved[$m[1]][$m[2]] ?? $value;
        }

        return $value;
    }
}
