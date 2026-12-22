<?php

namespace Sahmati\Laravel\Models;

/**
 * @property string $key
 * @property string $name
 * @property string $basis
 * @property string|null $legitimate_use
 * @property list<string> $data_items
 * @property string $description
 * @property int|null $retention_days
 * @property bool $child_blocked
 * @property string|null $child_exemption
 * @property bool $active
 */
class Purpose extends Model
{
    protected string $baseTable = 'purposes';

    protected $casts = [
        'data_items' => 'array',
        'child_blocked' => 'boolean',
        'active' => 'boolean',
        'retention_days' => 'integer',
    ];
}
