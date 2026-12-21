<?php

namespace Sahmati\Laravel\Models;

class BreachNotification extends Model
{
    protected string $baseTable = 'breach_notifications';

    protected $casts = [
        'content' => 'array',
        'sent_at' => 'datetime',
    ];
}
