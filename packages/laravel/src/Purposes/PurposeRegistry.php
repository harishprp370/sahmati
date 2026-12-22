<?php

namespace Sahmati\Laravel\Purposes;

use Illuminate\Contracts\Config\Repository;
use Sahmati\Laravel\Exceptions\SahmatiException;
use Sahmati\Laravel\Models\Purpose;

/**
 * Purposes are declared in config (source of truth) and synced to the
 * purposes table for records and reporting.
 */
class PurposeRegistry
{
    public function __construct(private Repository $config) {}

    /** @return array<string, array> */
    public function all(): array
    {
        return $this->config->get('sahmati.purposes', []);
    }

    public function exists(string $key): bool
    {
        return array_key_exists($key, $this->all());
    }

    /** Purpose definition with defaults filled in. */
    public function get(string $key): array
    {
        $purpose = $this->all()[$key] ?? throw SahmatiException::make(
            SahmatiException::UNKNOWN_PURPOSE,
            "Unknown purpose '{$key}'. Declare it in config/sahmati.php.",
        );

        return $purpose + [
            'key' => $key,
            'legitimate_use' => null,
            'retention_days' => null,
            'child_blocked' => false,
            'child_exemption' => null,
            'active' => true,
        ];
    }

    public function isConsentBased(string $key): bool
    {
        return $this->get($key)['basis'] === 'consent';
    }

    /** Child-blocked and not exempt (s.9(3), C-8). */
    /** Has a Fourth Schedule exemption (Rule 12): a blank value is no exemption. */
    public function isChildExempt(string $key): bool
    {
        return filled($this->get($key)['child_exemption'] ?? null);
    }

    /** Child-blocked and not exempt (s.9(3), C-8). */
    public function blockedForChildren(string $key): bool
    {
        return $this->get($key)['child_blocked'] && ! $this->isChildExempt($key);
    }

    /** Processor keys that work on this purpose (s.6(6), C-9). @return list<string> */
    public function processorsFor(string $key): array
    {
        $keys = [];
        foreach ($this->config->get('sahmati.processors', []) as $processorKey => $processor) {
            if (in_array($key, $processor['purposes'] ?? [], true)) {
                $keys[] = (string) $processorKey;
            }
        }

        return $keys;
    }

    /** Write config purposes to the table; deactivate removed ones. Returns count synced. */
    public function sync(): int
    {
        $keys = [];
        foreach (array_keys($this->all()) as $key) {
            $p = $this->get($key);
            Purpose::query()->updateOrCreate(['key' => $key], [
                'name' => $p['name'],
                'basis' => $p['basis'],
                'legitimate_use' => $p['legitimate_use'],
                'data_items' => $p['data_items'],
                'description' => $p['description'],
                'retention_days' => $p['retention_days'],
                'child_blocked' => $p['child_blocked'],
                'child_exemption' => $p['child_exemption'],
                'active' => $p['active'],
            ]);
            $keys[] = $key;
        }

        Purpose::query()->whereNotIn('key', $keys)->update(['active' => false]);

        return count($keys);
    }
}
