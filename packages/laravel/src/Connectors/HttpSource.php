<?php

namespace Sahmati\Laravel\Connectors;

use Closure;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Personal data held by another system reachable over HTTP.
 * A failed erase throws, so the erasure request is not marked complete.
 */
class HttpSource
{
    public function __construct(
        private string $name,
        private ?string $exportUrl,
        private ?string $eraseUrl,
        private array $headers = [],
        private string $eraseMethod = 'delete',
    ) {}

    public function export(PrincipalRef $ref): array
    {
        if ($this->exportUrl === null) {
            return [];
        }
        $response = $this->client()->get($this->url($this->exportUrl, $ref));
        if ($response->status() === 404) {
            return [];
        }
        $response->throw();

        return (array) $response->json();
    }

    /** @return list<string> */
    public function erase(PrincipalRef $ref, Closure $isHeld): array
    {
        $resource = "http:{$this->name}/{$ref->id}";
        if ($this->eraseUrl === null || $isHeld($resource)) {
            return [];
        }

        $response = $this->client()->send(strtoupper($this->eraseMethod), $this->url($this->eraseUrl, $ref), [
            'json' => ['principal' => $ref->toArray()],
        ]);
        if ($response->status() === 404) {
            return [];   // nothing there
        }
        if (! $response->successful()) {
            throw new RuntimeException("Erasure at '{$this->name}' failed with HTTP {$response->status()}.");
        }

        return [$resource];
    }

    private function client(): PendingRequest
    {
        return Http::withHeaders($this->headers)->acceptJson()->timeout(20)->retry(2, 500, throw: false);
    }

    private function url(string $template, PrincipalRef $ref): string
    {
        return strtr($template, ['{id}' => rawurlencode($ref->id), '{type}' => rawurlencode(class_basename($ref->type))]);
    }
}
