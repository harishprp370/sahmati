<?php

namespace Sahmati\Laravel\Models;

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

    public function notifications()
    {
        return $this->hasMany(BreachNotification::class);
    }
}
