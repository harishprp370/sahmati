<?php

namespace Sahmati\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static mixed config(?string $key = null, mixed $default = null)
 * @method static list<string> validateConfig()
 * @method static string specVersion()
 * @method static \Sahmati\Laravel\Purposes\PurposeRegistry purposes()
 * @method static \Sahmati\Laravel\Notices\NoticeManager notices()
 * @method static \Sahmati\Laravel\Consent\ConsentLedger consents()
 * @method static \Sahmati\Laravel\Principals\PrincipalManager principals()
 * @method static \Sahmati\Laravel\Requests\RequestManager requests()
 * @method static \Sahmati\Laravel\PersonalData\PersonalDataRegistry personalData()
 * @method static \Sahmati\Laravel\Logs\ProcessingLogger logs()
 * @method static \Sahmati\Laravel\Holds\HoldManager holds()
 * @method static \Sahmati\Laravel\Breaches\BreachManager breaches()
 * @method static \Sahmati\Laravel\Retention\RetentionManager retention()
 * @method static int checkDeadlines()
 * @method static \Sahmati\Laravel\Ui\PrivacyCentre ui()
 * @method static \Sahmati\Laravel\Processors\ProcessorNotifier processors()
 * @method static \Sahmati\Laravel\Models\ProcessingLog log(\Illuminate\Database\Eloquent\Model|\Sahmati\Laravel\Support\PrincipalRef|array $principal, string $action, ?string $purpose = null, ?string $resource = null, array $fields = [])
 * @method static \Sahmati\Laravel\Consent\PendingConsent consent(\Illuminate\Database\Eloquent\Model|\Sahmati\Laravel\Support\PrincipalRef|array $principal, string $purpose)
 *
 * @see \Sahmati\Laravel\Sahmati
 */
class Sahmati extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Sahmati\Laravel\Sahmati::class;
    }
}
