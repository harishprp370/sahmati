<?php

namespace Sahmati\Laravel\Tests\StaticAnalysis;

use Illuminate\Database\Eloquent\Model;
use Sahmati\Laravel\Concerns\HasConsents;
use Sahmati\Laravel\Concerns\HasPersonalData;

/**
 * Not run: PHPStan only analyses a trait where a class in its paths uses it,
 * so these give HasConsents and HasPersonalData a user.
 */
class PersonalDataUser extends Model
{
    use HasConsents;
    use HasPersonalData;
}
