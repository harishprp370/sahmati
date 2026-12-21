<?php

namespace Sahmati\Laravel\Models;

class Guardian extends Model
{
    public const KINDS = ['parent', 'disability_guardian'];

    public const METHODS = [
        'existing_record', 'self_declared', 'virtual_token', 'digilocker',
        'court_order', 'designated_authority', 'local_committee',
    ];

    protected string $baseTable = 'guardians';

    protected $casts = [
        'verified_at' => 'datetime',
    ];

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }
}
