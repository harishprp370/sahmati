<?php

namespace Sahmati\Laravel\Models;

class SharingLog extends Model
{
    protected string $baseTable = 'sharing_logs';

    protected $casts = [
        'data_items' => 'array',
        'at' => 'datetime',
    ];
}
