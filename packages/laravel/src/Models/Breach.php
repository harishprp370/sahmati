<?php

namespace Sahmati\Laravel\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property CarbonInterface $aware_at
 * @property CarbonInterface|null $occurred_at
 * @property string $kind
 * @property string $description
 * @property string|null $location
 * @property string|null $likely_impact
 * @property list<string>|null $data_items
 * @property int|null $affected_count
 * @property CarbonInterface|null $initial_notice_at
 * @property CarbonInterface $report_due_at
 * @property CarbonInterface|null $extension_until
 * @property CarbonInterface|null $reported_at
 * @property string|null $cause
 * @property string|null $mitigation
 * @property string|null $remediation
 * @property string|null $findings
 * @property string $status
 * @property CarbonInterface|null $due_soon_notified_at
 * @property CarbonInterface|null $overdue_notified_at
 */
class Breach extends Model
{
    public const KINDS = ['confidentiality', 'integrity', 'availability'];

    protected string $baseTable = 'breaches';

    protected $casts = [
        'aware_at' => 'datetime',
        'occurred_at' => 'datetime',
        'data_items' => 'array',
        'affected_count' => 'integer',
        'initial_notice_at' => 'datetime',
        'report_due_at' => 'datetime',
        'extension_until' => 'datetime',
        'reported_at' => 'datetime',
        'due_soon_notified_at' => 'datetime',
        'overdue_notified_at' => 'datetime',
    ];

    /** @return HasMany<BreachNotification, $this> */
    public function notifications(): HasMany
    {
        return $this->hasMany(BreachNotification::class);
    }
}
