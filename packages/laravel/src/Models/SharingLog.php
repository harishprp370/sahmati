<?php

namespace Sahmati\Laravel\Models;

use Carbon\CarbonInterface;

/**
 * @property string $principal_type
 * @property string $principal_id
 * @property string $recipient_id
 * @property string $recipient_kind
 * @property list<string> $data_items
 * @property string|null $purpose_key
 * @property CarbonInterface $at
 */
class SharingLog extends Model
{
    protected string $baseTable = 'sharing_logs';

    protected $casts = [
        'data_items' => 'array',
        'at' => 'datetime',
    ];
}
