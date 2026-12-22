<?php

namespace Sahmati\Laravel\Models;

/**
 * @property \Carbon\CarbonInterface $aware_at
 * @property \Carbon\CarbonInterface|null $occurred_at
 * @property string $kind
 * @property string $description
 * @property string|null $location
 * @property string|null $likely_impact
 * @property list<string>|null $data_items
 * @property int|null $affected_count
 * @property \Carbon\CarbonInterface|null $initial_notice_at
 * @property \Carbon\CarbonInterface $report_due_at
 * @property \Carbon\CarbonInterface|null $extension_until
 * @property \Carbon\CarbonInterface|null $reported_at
 * @property string|null $cause
 * @property string|null $mitigation
 * @property string|null $remediation
 * @property string|null $findings
 * @property string $status
 * @property \Carbon\CarbonInterface|null $due_soon_notified_at
 * @property \Carbon\CarbonInterface|null $overdue_notified_at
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

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<BreachNotification, $this> */
    public function notifications(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(BreachNotification::class);
    }
}
