<?php

namespace Sahmati\Laravel\Models;

use Carbon\CarbonInterface;

/**
 * @property string $principal_type
 * @property string $principal_id
 * @property string $name
 * @property string $contact
 * @property CarbonInterface $added_at
 * @property CarbonInterface|null $revoked_at
 */
class Nominee extends Model
{
    protected string $baseTable = 'nominees';

    protected $casts = [
        'added_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];
}
