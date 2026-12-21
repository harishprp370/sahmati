<?php

namespace Sahmati\Laravel;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model as Eloquent;
use Sahmati\Laravel\Consent\ConsentLedger;
use Sahmati\Laravel\Consent\PendingConsent;
use Sahmati\Laravel\Notices\NoticeManager;
use Sahmati\Laravel\Principals\PrincipalManager;
use Sahmati\Laravel\Purposes\PurposeRegistry;
use Sahmati\Laravel\Support\ConfigValidator;
use Sahmati\Laravel\Support\PrincipalRef;

class Sahmati
{
    public const SPEC_VERSION = '0.1.0';

    public function __construct(
        private Repository $repository,
        private Container $container,
    ) {}

    /** Reads config live, so runtime changes (and tests) are always seen. */
    public function config(?string $key = null, mixed $default = null): mixed
    {
        return $this->repository->get($key === null ? 'sahmati' : "sahmati.{$key}", $default);
    }

    /**
     * Check the config against spec rules.
     *
     * @return list<string> error messages; empty when valid
     */
    public function validateConfig(): array
    {
        return (new ConfigValidator)->validate($this->config() ?? []);
    }

    public function specVersion(): string
    {
        return self::SPEC_VERSION;
    }

    public function purposes(): PurposeRegistry
    {
        return $this->container->make(PurposeRegistry::class);
    }

    public function notices(): NoticeManager
    {
        return $this->container->make(NoticeManager::class);
    }

    public function consents(): ConsentLedger
    {
        return $this->container->make(ConsentLedger::class);
    }

    public function principals(): PrincipalManager
    {
        return $this->container->make(PrincipalManager::class);
    }

    public function requests(): \Sahmati\Laravel\Requests\RequestManager
    {
        return $this->container->make(\Sahmati\Laravel\Requests\RequestManager::class);
    }

    public function personalData(): \Sahmati\Laravel\PersonalData\PersonalDataRegistry
    {
        return $this->container->make(\Sahmati\Laravel\PersonalData\PersonalDataRegistry::class);
    }

    public function logs(): \Sahmati\Laravel\Logs\ProcessingLogger
    {
        return $this->container->make(\Sahmati\Laravel\Logs\ProcessingLogger::class);
    }

    public function holds(): \Sahmati\Laravel\Holds\HoldManager
    {
        return $this->container->make(\Sahmati\Laravel\Holds\HoldManager::class);
    }

    public function breaches(): \Sahmati\Laravel\Breaches\BreachManager
    {
        return $this->container->make(\Sahmati\Laravel\Breaches\BreachManager::class);
    }

    public function retention(): \Sahmati\Laravel\Retention\RetentionManager
    {
        return $this->container->make(\Sahmati\Laravel\Retention\RetentionManager::class);
    }

    /** Processor notifications on withdrawal and erasure. */
    public function processors(): \Sahmati\Laravel\Processors\ProcessorNotifier
    {
        return $this->container->make(\Sahmati\Laravel\Processors\ProcessorNotifier::class);
    }

    /** Helpers shared by the ready-made screens and API (consent forms, requests). */
    public function ui(): \Sahmati\Laravel\Ui\PrivacyCentre
    {
        return $this->container->make(\Sahmati\Laravel\Ui\PrivacyCentre::class);
    }

    /** Request and breach deadlines (R-7, B-2). Returns events fired. */
    public function checkDeadlines(): int
    {
        return $this->requests()->checkDeadlines() + $this->breaches()->checkDeadlines();
    }

    /** Shortcut for Sahmati::logs()->log(...). */
    public function log(Eloquent|PrincipalRef|array $principal, string $action, ?string $purpose = null, ?string $resource = null, array $fields = []): \Sahmati\Laravel\Models\ProcessingLog
    {
        return $this->logs()->log($principal, $action, $purpose, $resource, $fields);
    }

    /** Fluent consent for one person and purpose. */
    public function consent(Eloquent|PrincipalRef|array $principal, string $purpose): PendingConsent
    {
        return new PendingConsent($this->consents(), PrincipalRef::from($principal), $purpose);
    }
}
