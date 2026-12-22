<?php

namespace Sahmati\Laravel\Models;

use Carbon\CarbonInterface;

/** One resource erased for one person (H-6): never erased twice. */
/**
 * @property string $principal_type
 * @property string $principal_id
 * @property string $source
 * @property string $resource
 * @property string $resource_hash
 * @property string|null $request_id
 * @property int $generation
 * @property CarbonInterface $erased_at
 */
class Erasure extends Model
{
    protected string $baseTable = 'erasures';

    protected $casts = [
        'erased_at' => 'datetime',
        'generation' => 'integer',
    ];
}
