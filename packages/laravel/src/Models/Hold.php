<?php

namespace Sahmati\Laravel\Models;

/**
 * @property string $principal_type
 * @property string $principal_id
 * @property string $kind
 * @property string|null $law_ref
 * @property list<string>|null $scope
 * @property \Carbon\CarbonInterface|null $until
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
     * @param  \Illuminate\Database\Eloquent\Builder<self>  $query
     * @return \Illuminate\Database\Eloquent\Builder<self>
     */
    public function scopeActive(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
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
        static::saved(fn (self $m) => \Sahmati\Laravel\Consent\ConsentMemo::forgetFor($m));
        static::deleted(fn (self $m) => \Sahmati\Laravel\Consent\ConsentMemo::forgetFor($m));
    }
}
