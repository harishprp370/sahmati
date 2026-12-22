<?php

namespace Sahmati\Laravel\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Sahmati\Laravel\Consent\ConsentMemo;

/**
 * @property string $principal_type
 * @property string $principal_id
 * @property string $kind
 * @property string|null $law_ref
 * @property list<string>|null $scope
 * @property CarbonInterface|null $until
 * @property string|null $resource
 * @property string|null $resource_hash
 */
class Hold extends Model
{
    public const KINDS = ['legal', 'rule_8_3', 'purpose'];

    protected string $baseTable = 'holds';

    protected $casts = [
        'scope' => 'array',
        'until' => 'datetime',
    ];

    /** Active = no end date, or end date in the future (H-2). */
    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('until')->orWhere('until', '>', now()));
    }

    public function covers(string $item): bool
    {
        return $this->scope === null || in_array($item, $this->scope, true);
    }

    protected static function booted(): void
    {
        // A changed state or hold can change ConsentLedger::has() (R-2, C-8).
        static::saved(fn (self $m) => ConsentMemo::forgetFor($m));
        static::deleted(fn (self $m) => ConsentMemo::forgetFor($m));
    }
}
