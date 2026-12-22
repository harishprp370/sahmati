<?php

namespace Sahmati\Laravel\Concerns;

use Illuminate\Support\Collection;
use Sahmati\Laravel\Consent\ConsentLedger;
use Sahmati\Laravel\Consent\PendingConsent;
use Sahmati\Laravel\Models\Consent;
use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Add to your User model:
 *   $user->consent('marketing')->grant();
 *   $user->hasConsent('marketing');
 */
trait HasConsents
{
    public function consent(string $purpose): PendingConsent
    {
        return new PendingConsent(app(ConsentLedger::class), PrincipalRef::from($this), $purpose);
    }

    public function hasConsent(string $purpose): bool
    {
        return app(ConsentLedger::class)->has($this, $purpose);
    }

    /** @return Collection<int, Consent> */
    public function consentHistory(?string $purpose = null): Collection
    {
        return app(ConsentLedger::class)->history($this, $purpose);
    }
}
