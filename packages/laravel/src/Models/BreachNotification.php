<?php

namespace Sahmati\Laravel\Models;

use Carbon\CarbonInterface;

/**
 * @property string $principal_type
 * @property string $principal_id
 * @property string $breach_id
 * @property string $channel
 * @property array<string, mixed> $content
 * @property CarbonInterface $sent_at
 */
class BreachNotification extends Model
{
    protected string $baseTable = 'breach_notifications';

    protected $casts = [
        'content' => 'array',
        'sent_at' => 'datetime',
    ];
}
