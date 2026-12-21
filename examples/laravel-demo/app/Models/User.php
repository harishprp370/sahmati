<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Sahmati\Laravel\Concerns\HasConsents;
use Sahmati\Laravel\Concerns\HasPersonalData;

#[Fillable(['name', 'email', 'phone', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasConsents, HasFactory, HasPersonalData, Notifiable;

    /** Personal data Sahmati can export and erase; phone is stored encrypted. */
    protected array $personalData = ['name', 'email', 'phone' => 'encrypt|mask'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /** email is NOT NULL and unique, so anonymise it to a unique placeholder. */
    public function anonymisedValue(string $field): mixed
    {
        return match ($field) {
            'email' => "erased-{$this->getKey()}@invalid.example",
            'name' => 'Erased user',
            default => null,
        };
    }
}
