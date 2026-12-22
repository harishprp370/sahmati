<?php

namespace Sahmati\Laravel\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Sahmati\Laravel\Consent\ConsentMemo;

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
 * @property CarbonInterface $at
 * @property int|null $seq
 */
class Consent extends Model
{
    public const GRANT = 'grant';

    public const DENY = 'deny';

    public const WITHDRAW = 'withdraw';

    protected string $baseTable = 'consents';

    protected $casts = [
        'at' => 'datetime',
        'seq' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Consent records are append-only (C-1).');
        });
        static::created(fn (self $c) => ConsentMemo::forgetFor($c));
    }

    /** @return BelongsTo<Notice, $this> */
    public function notice(): BelongsTo
    {
        return $this->belongsTo(Notice::class);
    }
}
