<?php

namespace Sahmati\Laravel\Models;

class Purpose extends Model
{
    protected string $baseTable = 'purposes';

    protected $casts = [
        'data_items' => 'array',
        'child_blocked' => 'boolean',
        'active' => 'boolean',
        'retention_days' => 'integer',
    ];
}
