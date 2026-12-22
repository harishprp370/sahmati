<?php

namespace Sahmati\Laravel\Models;

/**
 * @property string $principal_type
 * @property string $principal_id
 * @property bool $is_child
 * @property \Carbon\CarbonInterface|null $restricted_at
 * @property \Carbon\CarbonInterface|null $anonymised_at
 * @property \Carbon\CarbonInterface|null $last_activity_at
 * @property \Carbon\CarbonInterface|null $notified_inactivity_at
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
    ];

    protected static function booted(): void
    {
        // A changed state or hold can change ConsentLedger::has() (R-2, C-8).
        static::saved(fn (self $m) => \Sahmati\Laravel\Consent\ConsentMemo::forgetFor($m));
        static::deleted(fn (self $m) => \Sahmati\Laravel\Consent\ConsentMemo::forgetFor($m));
    }
}
