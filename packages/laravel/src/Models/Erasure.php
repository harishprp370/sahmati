<?php

namespace Sahmati\Laravel\Models;

/** One resource erased for one person (H-6): never erased twice. */
class Erasure extends Model
{
    protected string $baseTable = 'erasures';

    protected $casts = [
        'erased_at' => 'datetime',
    ];
}
