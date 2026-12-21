<?php

namespace Sahmati\Laravel\Models;

class NoticeDelivery extends Model
{
    protected string $baseTable = 'notice_deliveries';

    protected $casts = [
        'sent_at' => 'datetime',
        'acknowledged_at' => 'datetime',
    ];
}
