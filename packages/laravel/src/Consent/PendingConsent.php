<?php

namespace Sahmati\Laravel\Consent;

use Sahmati\Laravel\Models\Consent;
use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Fluent helper: $user->consent('marketing')->grant().
 */
class PendingConsent
{
    public function __construct(
        private ConsentLedger $ledger,
        private PrincipalRef $principal,
        private string $purpose,
    ) {}

    public function grant(string $source = 'web', array $options = []): Consent
    {
        return $this->ledger->grant($this->principal, $this->purpose, ['source' => $source] + $options);
    }

    public function deny(string $source = 'web', array $options = []): Consent
    {
        return $this->ledger->deny($this->principal, $this->purpose, ['source' => $source] + $options);
    }

    public function withdraw(array $options = []): ?Consent
    {
        return $this->ledger->withdraw($this->principal, $this->purpose, $options);
    }

    public function state(): string
    {
        return $this->ledger->state($this->principal, $this->purpose);
    }

    public function allowed(): bool
    {
        return $this->ledger->has($this->principal, $this->purpose);
    }
}
