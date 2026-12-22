<?php

namespace Sahmati\Laravel\Models;

use Carbon\CarbonInterface;

/**
 * @property string $principal_type
 * @property string $principal_id
 * @property string|null $actor
 * @property string $action
 * @property string|null $purpose_key
 * @property string|null $resource
 * @property array<array-key, mixed>|null $fields
 * @property CarbonInterface $at
 */
class ProcessingLog extends Model
{
    protected string $baseTable = 'processing_logs';

    protected $casts = [
        'fields' => 'array',
        'at' => 'datetime',
    ];
}
