<?php

namespace Sahmati\Laravel\Concerns;

/**
 * Mark a model's personal-data fields (Rule 6(1)(a)).
 *
 *   protected array $personalData = ['name', 'phone' => 'encrypt', 'pan' => 'encrypt|mask'];
 *
 * - 'encrypt' adds Laravel's encrypted cast (store as TEXT columns).
 * - 'mask' fields are masked by default in masked().
 * Override anonymisedValue() for columns that can't be null (e.g. unique email).
 * Set `protected bool $deleteOnErasure = true;` to delete rows instead of anonymising.
 */
trait HasPersonalData
{
    public function initializeHasPersonalData(): void
    {
        $casts = [];
        foreach ($this->personalDataFields() as $field => $flags) {
            if (in_array('encrypt', $flags, true)) {
                $casts[$field] = 'encrypted';
            }
        }
        $this->mergeCasts($casts);
    }

    /** @return array<string, list<string>> field => flags */
    public function personalDataFields(): array
    {
        $fields = [];
        foreach ($this->personalData ?? [] as $key => $value) {
            is_int($key)
                ? $fields[$value] = []
                : $fields[$key] = array_filter(explode('|', (string) $value));
        }

        return $fields;
    }

    /** Personal data of this row, for access requests (s.11). */
    public function personalDataExport(): array
    {
        return collect($this->personalDataFields())
            ->mapWithKeys(fn ($flags, $field) => [$field => $this->getAttribute($field)])
            ->all();
    }

    /** Value with all but the last 4 characters hidden. */
    public function masked(string $field, int $visible = 4): ?string
    {
        $value = $this->getAttribute($field);
        if ($value === null) {
            return null;
        }
        $value = (string) $value;
        $length = mb_strlen($value);
        $keep = min($visible, intdiv($length, 2));

        return str_repeat('•', $length - $keep).($keep > 0 ? mb_substr($value, -$keep) : '');
    }

    /** Replacement used when anonymising. Default: null. */
    public function anonymisedValue(string $field): mixed
    {
        return null;
    }

    public function shouldDeleteOnErasure(): bool
    {
        return (bool) ($this->deleteOnErasure ?? false);
    }

    /** Resource name used in logs and holds, e.g. "customers/12". */
    public function personalDataResource(): string
    {
        return $this->getTable().'/'.$this->getKey();
    }

    public function anonymisePersonalData(): void
    {
        foreach (array_keys($this->personalDataFields()) as $field) {
            $this->setAttribute($field, $this->anonymisedValue($field));
        }
        $this->saveQuietly();   // no observers: they might copy the data elsewhere again
    }
}
