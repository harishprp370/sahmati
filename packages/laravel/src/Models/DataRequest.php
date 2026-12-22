<?php

namespace Sahmati\Laravel\Models;

use Carbon\CarbonInterface;

/**
 * @property string $principal_type
 * @property string $principal_id
 * @property string $type
 * @property string $status
 * @property string $actor
 * @property string $identity_method
 * @property array<string, mixed>|null $details
 * @property CarbonInterface $due_at
 * @property string|null $rejected_reason
 * @property string|null $rejected_note
 * @property array<string, mixed>|null $response
 * @property array<string, mixed>|null $progress
 * @property CarbonInterface|null $overdue_notified_at
 * @property CarbonInterface|null $completed_at
 */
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
