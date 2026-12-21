<?php

namespace Sahmati\Laravel\Models;

class PrincipalState extends Model
{
    protected string $baseTable = 'principal_states';

    protected $casts = [
        'is_child' => 'boolean',
        'restricted_at' => 'datetime',
        'anonymised_at' => 'datetime',
        'last_activity_at' => 'datetime',
        'notified_inactivity_at' => 'datetime',
    ];
}
