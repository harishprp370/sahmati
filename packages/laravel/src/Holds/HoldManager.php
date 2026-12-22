<?php

namespace Sahmati\Laravel\Holds;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Sahmati\Laravel\Models\Hold;
use Sahmati\Laravel\Support\InsertOnce;
use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Holds stop erasure of data that must be kept (s.8(7), s.12(3), Rule 8(3)).
 */
class HoldManager
{
    /**
     * Add a hold. $scope lists the resources held ("orders/1"); null holds everything.
     *
     * @param  list<string>|null  $scope
     */
    public function add(
        Eloquent|PrincipalRef|array $principal,
        string $kind,
        ?string $lawRef = null,
        ?DateTimeInterface $until = null,
        ?array $scope = null,
    ): Hold {
        if (! in_array($kind, Hold::KINDS, true)) {
            throw new InvalidArgumentException("Unknown hold kind '{$kind}'.");
        }

        return Hold::query()->create(PrincipalRef::from($principal)->columns() + [
            'kind' => $kind,
            'law_ref' => $lawRef,
            'until' => $until,
            'scope' => $scope,
        ]);
    }

    /**
     * End a hold now (H-2): its `until` becomes now, so it no longer covers anything and the
     * retention job erases what it kept (H-3). The row stays as a record; an ended hold is unchanged.
     */
    public function release(Hold|string $hold, ?DateTimeInterface $at = null): Hold
    {
        $hold = $hold instanceof Hold ? $hold : Hold::query()->findOrFail($hold);
        $at ??= now();
        Hold::query()->whereKey($hold->getKey())
            ->where(fn ($q) => $q->whereNull('until')->orWhere('until', '>', $at))
            ->update(['until' => $at, 'updated_at' => now()]);

        return $hold->refresh();
    }

    /** @return Collection<int, Hold> */
    public function active(Eloquent|PrincipalRef|array $principal): Collection
    {
        return Hold::query()->where(PrincipalRef::from($principal)->columns())->active()->get();
    }

    public function isHeld(Eloquent|PrincipalRef|array $principal, string $resource): bool
    {
        return $this->active($principal)->contains(fn (Hold $h) => $h->covers($resource));
    }

    /**
     * R-2: a restricted person's data may still be used for a purpose that a hold
     * names explicitly, e.g. scope ['purpose:billing'] for tax records.
     */
    public function coversPurpose(Eloquent|PrincipalRef|array $principal, string $purpose): bool
    {
        return $this->active($principal)->contains(fn (Hold $h) => in_array("purpose:{$purpose}", $h->scope ?? [], true));
    }

    /**
     * Rule 8(3): keep logged data for at least a year from processing (H-1).
     * One hold row per logged resource, so each resource is kept only as long as its
     * own logs require. Insert-or-ignore on a unique key, then a conditional update,
     * so concurrent logs never lose an extension.
     */
    public function extendLogHold(PrincipalRef $ref, ?string $resource, DateTimeInterface $until): void
    {
        if ($resource === null) {
            return;
        }

        $key = $ref->columns() + ['resource_hash' => hash('sha256', $resource)];
        $inserted = InsertOnce::into(Hold::query(), $key + [
            'id' => (string) Str::ulid(),
            'kind' => 'rule_8_3',
            'resource' => $resource,
            'law_ref' => 'DPDP Rules 2025, rule 8(3)',
            'scope' => json_encode([$resource]),
            'until' => $until,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if (! $inserted) {
            Hold::query()->where($key)->where('until', '<', $until)->update(['until' => $until, 'updated_at' => now()]);
        }
    }

    /** Summary for responses: kind, law_ref, until. */
    /** @param  Collection<int, Hold>  $holds */
    public function describe(Collection $holds): array
    {
        return $holds->map(fn (Hold $h) => [
            'kind' => $h->kind,
            'law_ref' => $h->law_ref,
            'until' => $h->until?->toIso8601ZuluString(),
            'scope' => $h->scope,
        ])->values()->all();
    }
}
