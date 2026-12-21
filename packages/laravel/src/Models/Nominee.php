<?php

namespace Sahmati\Laravel\Models;

class Nominee extends Model
{
    protected string $baseTable = 'nominees';

    protected $casts = [
        'added_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];
}
