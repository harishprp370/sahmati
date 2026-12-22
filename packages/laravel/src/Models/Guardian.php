<?php

namespace Sahmati\Laravel\Models;

use Carbon\CarbonInterface;

/**
 * @property string $principal_type
 * @property string $principal_id
 * @property string $guardian_type
 * @property string $guardian_id
 * @property string $kind
 * @property string $verification_method
 * @property string|null $verification_ref
 * @property CarbonInterface|null $verified_at
 */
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
