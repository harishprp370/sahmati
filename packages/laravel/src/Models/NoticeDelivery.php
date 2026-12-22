<?php

namespace Sahmati\Laravel\Models;

/**
 * @property string $principal_type
 * @property string $principal_id
 * @property string $notice_id
 * @property string $channel
 * @property \Carbon\CarbonInterface $sent_at
 * @property \Carbon\CarbonInterface|null $acknowledged_at
 */
class NoticeDelivery extends Model
{
    protected string $baseTable = 'notice_deliveries';

    protected $casts = [
        'sent_at' => 'datetime',
        'acknowledged_at' => 'datetime',
    ];
}
