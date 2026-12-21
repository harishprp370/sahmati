<?php

namespace Sahmati\Laravel\Models;

class Marker extends Model
{
    protected string $baseTable = 'markers';

    protected $casts = [
        'at' => 'datetime',
    ];

    /** Run $callback once per key; later calls are skipped. */
    public static function once(string $key, callable $callback): bool
    {
        if (static::query()->where('key', $key)->exists()) {
            return false;
        }
        static::query()->create(['key' => $key, 'at' => now()]);
        $callback();

        return true;
    }
}
