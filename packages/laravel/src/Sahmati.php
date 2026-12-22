<?php

namespace Sahmati\Laravel;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model as Eloquent;
use Sahmati\Laravel\Breaches\BreachManager;
use Sahmati\Laravel\Consent\ConsentLedger;
use Sahmati\Laravel\Consent\PendingConsent;
use Sahmati\Laravel\Holds\HoldManager;
use Sahmati\Laravel\Logs\ProcessingLogger;
use Sahmati\Laravel\Models\ProcessingLog;
use Sahmati\Laravel\Notices\NoticeManager;
use Sahmati\Laravel\PersonalData\PersonalDataRegistry;
use Sahmati\Laravel\Principals\PrincipalManager;
use Sahmati\Laravel\Processors\ProcessorNotifier;
use Sahmati\Laravel\Purposes\PurposeRegistry;
use Sahmati\Laravel\Requests\RequestManager;
use Sahmati\Laravel\Retention\RetentionManager;
use Sahmati\Laravel\Support\ConfigValidator;
use Sahmati\Laravel\Support\PrincipalRef;
use Sahmati\Laravel\Ui\PrivacyCentre;

class Sahmati
{
    public const SPEC_VERSION = '0.2.0';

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

    public function requests(): RequestManager
    {
        return $this->container->make(RequestManager::class);
    }

    public function personalData(): PersonalDataRegistry
    {
        return $this->container->make(PersonalDataRegistry::class);
    }

    public function logs(): ProcessingLogger
    {
        return $this->container->make(ProcessingLogger::class);
    }

    public function holds(): HoldManager
    {
        return $this->container->make(HoldManager::class);
    }

    public function breaches(): BreachManager
    {
        return $this->container->make(BreachManager::class);
    }

    public function retention(): RetentionManager
    {
        return $this->container->make(RetentionManager::class);
    }

    /** Processor notifications on withdrawal and erasure. */
    public function processors(): ProcessorNotifier
    {
        return $this->container->make(ProcessorNotifier::class);
    }

    /** Helpers shared by the ready-made screens and API (consent forms, requests). */
    public function ui(): PrivacyCentre
    {
        return $this->container->make(PrivacyCentre::class);
    }

    /** Request and breach deadlines (R-7, B-2). Returns events fired. */
    public function checkDeadlines(): int
    {
        return $this->requests()->checkDeadlines() + $this->breaches()->checkDeadlines();
    }

    /** Shortcut for Sahmati::logs()->log(...). */
    public function log(Eloquent|PrincipalRef|array $principal, string $action, ?string $purpose = null, ?string $resource = null, array $fields = []): ProcessingLog
    {
        return $this->logs()->log($principal, $action, $purpose, $resource, $fields);
    }

    /** Fluent consent for one person and purpose. */
    public function consent(Eloquent|PrincipalRef|array $principal, string $purpose): PendingConsent
    {
        return new PendingConsent($this->consents(), PrincipalRef::from($principal), $purpose);
    }
}
