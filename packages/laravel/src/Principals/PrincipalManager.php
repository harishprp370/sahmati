<?php

namespace Sahmati\Laravel\Principals;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model as Eloquent;
use InvalidArgumentException;
use Sahmati\Laravel\Models\Consent;
use Sahmati\Laravel\Models\DataRequest;
use Sahmati\Laravel\Models\Guardian;
use Sahmati\Laravel\Models\Nominee;
use Sahmati\Laravel\Models\PrincipalState;
use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Per-person state (child flag, restriction, activity) and guardians.
 */
class PrincipalManager
{
    public function state(Eloquent|PrincipalRef|array $principal): ?PrincipalState
    {
        return PrincipalState::query()->where(PrincipalRef::from($principal)->columns())->first();
    }

    /** Create or update state fields (is_child, last_activity_at, ...). */
    public function set(Eloquent|PrincipalRef|array $principal, array $attributes): PrincipalState
    {
        return PrincipalState::query()->updateOrCreate(PrincipalRef::from($principal)->columns(), $attributes);
    }

    /**
     * Start a new erasure for the person (H-6): the erasure generation goes up by one, so data
     * that came back after an earlier erasure is erased again. Returns the new generation.
     */
    /**
     * After an erasure (H-7): remove personal data Sahmati itself keeps about the person.
     * Consent records keep what was decided, for which notice and when (s.6(10)) but lose ip and
     * user agent; closed requests lose their details; nominees are revoked and cleared.
     */
    public function scrub(Eloquent|PrincipalRef|array $principal): void
    {
        $ref = PrincipalRef::from($principal);
        Consent::query()->where($ref->columns())
            ->where(fn ($q) => $q->whereNotNull('ip')->orWhereNotNull('user_agent'))
            ->update(['ip' => null, 'user_agent' => null]);
        DataRequest::query()->where($ref->columns())->whereNotNull('details')
            ->whereIn('status', ['completed', 'rejected'])->update(['details' => null, 'updated_at' => now()]);
        Nominee::query()->where($ref->columns())->whereNull('revoked_at')->update(['revoked_at' => now()]);
        Nominee::query()->where($ref->columns())
            ->where(fn ($q) => $q->where('name', '!=', '')->orWhere('contact', '!=', ''))
            ->update(['name' => '', 'contact' => '', 'updated_at' => now()]);
    }

    public function startErasure(Eloquent|PrincipalRef|array $principal): int
    {
        $ref = PrincipalRef::from($principal);
        $this->set($ref, []);
        PrincipalState::query()->where($ref->columns())->increment('erasure_generation');

        return (int) $this->state($ref)?->erasure_generation;
    }

    public function markChild(Eloquent|PrincipalRef|array $principal, bool $isChild = true): PrincipalState
    {
        return $this->set($principal, ['is_child' => $isChild]);
    }

    public function isChild(Eloquent|PrincipalRef|array $principal): bool
    {
        return (bool) $this->state($principal)?->is_child;
    }

    public function isRestricted(Eloquent|PrincipalRef|array $principal): bool
    {
        return $this->state($principal)?->restricted_at !== null;
    }

    /** The person approached the fiduciary (s.8(11)); resets inactivity. */
    public function touch(Eloquent|PrincipalRef|array $principal): PrincipalState
    {
        return $this->set($principal, ['last_activity_at' => now(), 'notified_inactivity_at' => null]);
    }

    /**
     * Record a parent or lawful guardian (s.9, Rules 10–11).
     *
     * @param  bool|DateTimeInterface  $verified  true = verified now
     */
    public function addGuardian(
        Eloquent|PrincipalRef|array $principal,
        Eloquent|PrincipalRef|array $guardian,
        string $kind,
        string $verificationMethod,
        bool|DateTimeInterface $verified = false,
        ?string $verificationRef = null,
    ): Guardian {
        if (! in_array($kind, Guardian::KINDS, true)) {
            throw new InvalidArgumentException("Unknown guardian kind '{$kind}'.");
        }
        if (! in_array($verificationMethod, Guardian::METHODS, true)) {
            throw new InvalidArgumentException("Unknown verification method '{$verificationMethod}'.");
        }

        $g = PrincipalRef::from($guardian);

        return Guardian::query()->create(PrincipalRef::from($principal)->columns() + [
            'guardian_type' => $g->type,
            'guardian_id' => $g->id,
            'kind' => $kind,
            'verification_method' => $verificationMethod,
            'verification_ref' => $verificationRef,
            'verified_at' => $verified === true ? now() : ($verified ?: null),
        ]);
    }

    public function verifiedGuardian(Eloquent|PrincipalRef|array $principal, ?string $guardianId): ?Guardian
    {
        if ($guardianId === null) {
            return null;
        }

        return Guardian::query()
            ->where(PrincipalRef::from($principal)->columns())
            ->whereKey($guardianId)
            ->whereNotNull('verified_at')
            ->first();
    }
}
