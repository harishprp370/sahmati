<?php

namespace Sahmati\Laravel\PersonalData;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model as Eloquent;
use InvalidArgumentException;
use Sahmati\Laravel\Concerns\HasPersonalData;
use Sahmati\Laravel\Holds\HoldManager;
use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Where a person's data lives, so Sahmati can export and erase it.
 *
 *   Sahmati::personalData()->model(User::class);                  // the person's own row
 *   Sahmati::personalData()->model(Order::class, 'user_id');      // rows that belong to them
 *   Sahmati::personalData()->handler('crm', export: fn ($ref) => [...], erase: fn ($ref, $isHeld) => [...]);
 */
class PersonalDataRegistry
{
    /** @var array<string, array{export: Closure, erase: Closure}> */
    private array $handlers = [];

    public function __construct(private HoldManager $holds, private Config $config) {}

    /**
     * @param  class-string<Eloquent>  $class  model using HasPersonalData
     * @param  string|null  $foreignKey  column holding the principal id; null = the model is the principal
     */
    public function model(string $class, ?string $foreignKey = null, ?string $name = null): self
    {
        if (! in_array(HasPersonalData::class, class_uses_recursive($class), true)) {
            throw new InvalidArgumentException("{$class} must use the HasPersonalData trait.");
        }

        $query = function (PrincipalRef $ref) use ($class, $foreignKey): Builder {
            $model = new $class;

            return $foreignKey === null
                ? $class::query()->where($model->getKeyName(), $ref->id)
                : $class::query()->where($foreignKey, $ref->id);
        };

        $name ??= (new $class)->getTable();

        return $this->handler(
            $name,
            export: fn (PrincipalRef $ref) => $query($ref)->get()->map->personalDataExport()->all(),
            erase: function (PrincipalRef $ref, Closure $isHeld) use ($query) {
                $done = [];
                foreach ($query($ref)->get() as $row) {
                    $resource = $row->personalDataResource();
                    if ($isHeld($resource)) {
                        continue;
                    }
                    $row->shouldDeleteOnErasure() || $this->config->get('sahmati.erasure.mode') === 'delete'
                        ? $row->delete()
                        : $row->anonymisePersonalData();
                    $done[] = $resource;
                }

                return $done;
            },
        );
    }

    /**
     * Custom data source (an API, a file store, ...).
     *
     * @param  Closure(PrincipalRef): array  $export
     * @param  Closure(PrincipalRef, Closure(string): bool): list<string>  $erase  returns resources erased
     */
    public function handler(string $name, Closure $export, Closure $erase): self
    {
        $this->handlers[$name] = ['export' => $export, 'erase' => $erase];

        return $this;
    }

    public function names(): array
    {
        return array_keys($this->handlers);
    }

    /** @return array<string, array> */
    public function export(PrincipalRef $ref): array
    {
        return array_map(fn ($h) => ($h['export'])($ref), $this->handlers);
    }

    /**
     * Erase everything not under an active hold.
     *
     * @return list<string> resources erased
     */
    public function erase(PrincipalRef $ref): array
    {
        $isHeld = fn (string $resource) => $this->holds->isHeld($ref, $resource);

        $done = [];
        foreach ($this->handlers as $h) {
            array_push($done, ...($h['erase'])($ref, $isHeld));
        }

        return $done;
    }
}
