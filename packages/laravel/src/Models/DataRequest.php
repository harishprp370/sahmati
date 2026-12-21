<?php

namespace Sahmati\Laravel\Models;

class DataRequest extends Model
{
    public const TYPES = ['access', 'correction', 'completion', 'update', 'erasure', 'grievance', 'nomination'];
    public const STATUSES = ['open', 'verified', 'in_progress', 'completed', 'rejected'];
    public const REJECT_REASONS = ['unverifiable', 'frivolous', 'legal_retention', 'not_a_principal', 'other'];

    protected string $baseTable = 'data_requests';

    protected $casts = [
        'details' => 'array',
        'response' => 'encrypted:array',   // access exports contain personal data
        'progress' => 'encrypted:array',   // erasure progress, incl. identifiers captured for processors
        'due_at' => 'datetime',
        'overdue_notified_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function isClosed(): bool
    {
        return in_array($this->status, ['completed', 'rejected'], true);
    }
}
