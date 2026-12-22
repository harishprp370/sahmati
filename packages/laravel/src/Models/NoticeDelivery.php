<?php

namespace Sahmati\Laravel\Models;

use Carbon\CarbonInterface;

/**
 * @property string $principal_type
 * @property string $principal_id
 * @property string $notice_id
 * @property string $channel
 * @property CarbonInterface $sent_at
 * @property CarbonInterface|null $acknowledged_at
 */
class NoticeDelivery extends Model
{
    protected string $baseTable = 'notice_deliveries';

    protected $casts = [
        'sent_at' => 'datetime',
        'acknowledged_at' => 'datetime',
    ];
}
