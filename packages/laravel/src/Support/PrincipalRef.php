<?php

namespace Sahmati\Laravel\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * A reference to the app's own person record (spec: "Principal reference").
 * Sahmati never copies the person's data; it stores only type + id.
 */
final class PrincipalRef
{
    public function __construct(
        public readonly string $type,
        public readonly string $id,
    ) {
        // An empty id would match nothing, or, in a path or pattern, everyone.
        if (trim($type) === '' || trim($id) === '') {
            throw new \InvalidArgumentException('A principal needs a type and an id; an unsaved model has no id yet.');
        }
    }

    public static function from(Model|self|array $principal): self
    {
        return match (true) {
            $principal instanceof self => $principal,
            $principal instanceof Model => new self($principal->getMorphClass(), (string) $principal->getKey()),
            default => new self((string) $principal['type'], (string) $principal['id']),
        };
    }

    /** @return array{principal_type: string, principal_id: string} */
    public function columns(): array
    {
        return ['principal_type' => $this->type, 'principal_id' => $this->id];
    }

    /** @return array{type: string, id: string} */
    public function toArray(): array
    {
        return ['type' => $this->type, 'id' => $this->id];
    }
}
