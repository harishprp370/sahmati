<?php

namespace Sahmati\Laravel\Models;

class ProcessorNotification extends Model
{
    protected string $baseTable = 'processor_notifications';

    protected $casts = [
        'payload' => 'encrypted:array',   // may carry identifiers such as an email
        'attempts' => 'integer',
        'delivered_at' => 'datetime',
    ];
}
