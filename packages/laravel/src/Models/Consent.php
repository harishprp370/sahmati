<?php

namespace Sahmati\Laravel\Models;

use LogicException;

/**
 * Append-only consent record (C-1). Rows are never updated.
 */
class Consent extends Model
{
    public const GRANT = 'grant';
    public const DENY = 'deny';
    public const WITHDRAW = 'withdraw';

    protected string $baseTable = 'consents';

    protected $casts = [
        'at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Consent records are append-only (C-1).');
        });
        static::created(fn (self $c) => \Sahmati\Laravel\Consent\ConsentMemo::forgetFor($c));
    }

    public function notice()
    {
        return $this->belongsTo(Notice::class);
    }
}
