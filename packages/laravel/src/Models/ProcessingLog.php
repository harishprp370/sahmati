<?php

namespace Sahmati\Laravel\Models;

class ProcessingLog extends Model
{
    protected string $baseTable = 'processing_logs';

    protected $casts = [
        'fields' => 'array',
        'at' => 'datetime',
    ];
}
