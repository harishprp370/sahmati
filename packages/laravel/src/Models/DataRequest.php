<?php

namespace Sahmati\Laravel\Models;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\DecryptException;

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
 * @property string|null $handled_by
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

    /**
     * A value encrypted with a key that is neither APP_KEY nor in APP_PREVIOUS_KEYS reads as
     * `['unreadable' => true]` (plus `'export' => 'unreadable'` on access requests) instead of
     * throwing, so lists, the privacy centre and erasure keep working after a key change.
     */
    public function fromEncryptedString($value)
    {
        try {
            return parent::fromEncryptedString($value);
        } catch (DecryptException) {
            return json_encode(['unreadable' => true] + ($this->type === 'access' ? ['export' => 'unreadable'] : []));
        }
    }

    public function isClosed(): bool
    {
        return in_array($this->status, ['completed', 'rejected'], true);
    }

    /**
     * The access export can still be downloaded: checked at read time, so an export older
     * than requests.export_days is never served, even if the retention job has not run.
     */
    public function exportAvailable(): bool
    {
        $days = max(1, (int) config('sahmati.requests.export_days', 30));

        return $this->type === 'access' && $this->status === 'completed'
            && is_array($this->response['export'] ?? null)
            && $this->completed_at !== null && $this->completed_at->greaterThan(now()->subDays($days));
    }
}
