<?php

namespace Sahmati\Laravel\Models;

use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Sahmati\Laravel\Support\InsertOnce;

/**
 * @property string $key
 * @property CarbonInterface $at
 */
class Marker extends Model
{
    protected string $baseTable = 'markers';

    protected $casts = [
        'at' => 'datetime',
    ];

    /** Run $callback once per key; later calls are skipped. */
    public static function once(string $key, callable $callback): bool
    {
        $model = new self;
        $inserted = InsertOnce::into(static::query(), [
            $model->getKeyName() => (string) Str::ulid(),
            'key' => $key, 'at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if (! $inserted) {
            return false;   // another run got here first
        }

        try {
            $callback();
        } catch (\Throwable $e) {
            static::query()->where('key', $key)->delete();   // let the next run retry
            throw $e;
        }

        return true;
    }
}
