<?php

namespace Sahmati\Laravel\Models;

use Carbon\CarbonInterface;

/**
 * @property string $principal_type
 * @property string $principal_id
 * @property string $processor
 * @property string $event
 * @property array<string, mixed> $payload
 * @property string $channel
 * @property string $status
 * @property int $attempts
 * @property string|null $last_error
 * @property CarbonInterface|null $delivered_at
 */
class ProcessorNotification extends Model
{
    protected string $baseTable = 'processor_notifications';

    protected $casts = [
        'payload' => 'encrypted:array',   // may carry identifiers such as an email
        'attempts' => 'integer',
        'delivered_at' => 'datetime',
    ];
}
