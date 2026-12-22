<?php

namespace Sahmati\Laravel\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model as Eloquent;

/**
 * Base for Sahmati models: ULID keys, configurable table prefix.
 *
 * @property string $id
 * @property \Carbon\CarbonInterface|null $created_at
 * @property \Carbon\CarbonInterface|null $updated_at
 */
abstract class Model extends Eloquent
{
    use HasUlids;

    protected $guarded = [];

    /** Table name without prefix. */
    protected string $baseTable;

    public function getTable(): string
    {
        return config('sahmati.table_prefix', 'sahmati_').$this->baseTable;
    }

    /** Dates serialise as ISO 8601 UTC ("2027-07-01T10:00:00Z"), as in the spec. */
    protected function serializeDate(\DateTimeInterface $date): string
    {
        return \Carbon\CarbonImmutable::instance($date)->utc()->toIso8601ZuluString();
    }
}
