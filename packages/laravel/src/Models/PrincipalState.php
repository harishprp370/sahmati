<?php

namespace Sahmati\Laravel\Models;

use Carbon\CarbonInterface;
use Sahmati\Laravel\Consent\ConsentMemo;

/**
 * @property string $principal_type
 * @property string $principal_id
 * @property bool $is_child
 * @property CarbonInterface|null $restricted_at
 * @property CarbonInterface|null $anonymised_at
 * @property CarbonInterface|null $last_activity_at
 * @property CarbonInterface|null $notified_inactivity_at
 * @property CarbonInterface|null $inactivity_erased_at
 * @property int $erasure_generation
 */
class PrincipalState extends Model
{
    protected string $baseTable = 'principal_states';

    protected $casts = [
        'is_child' => 'boolean',
        'restricted_at' => 'datetime',
        'anonymised_at' => 'datetime',
        'last_activity_at' => 'datetime',
        'notified_inactivity_at' => 'datetime',
        'inactivity_erased_at' => 'datetime',
        'erasure_generation' => 'integer',
    ];

    protected static function booted(): void
    {
        // A changed state or hold can change ConsentLedger::has() (R-2, C-8).
        static::saved(fn (self $m) => ConsentMemo::forgetFor($m));
        static::deleted(fn (self $m) => ConsentMemo::forgetFor($m));
    }
}
