<?php

namespace Sahmati\Laravel\Models;

use LogicException;

/**
 * Append-only consent record (C-1). Rows are never updated.
 *
 * @property string $principal_type
 * @property string $principal_id
 * @property string $purpose_key
 * @property string $notice_id
 * @property string $action
 * @property string $actor
 * @property string|null $actor_ref
 * @property string $source
 * @property string|null $ip
 * @property string|null $user_agent
 * @property \Carbon\CarbonInterface $at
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

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<Notice, $this> */
    public function notice(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Notice::class);
    }
}
