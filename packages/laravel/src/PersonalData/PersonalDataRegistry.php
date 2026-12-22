<?php

namespace Sahmati\Laravel\PersonalData;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Sahmati\Laravel\Concerns\HasPersonalData;
use Sahmati\Laravel\Connectors\HttpSource;
use Sahmati\Laravel\Connectors\StorageSource;
use Sahmati\Laravel\Holds\HoldManager;
use Sahmati\Laravel\Models\Erasure;
use Sahmati\Laravel\Support\InsertOnce;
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
    /** @var array<string, array{export: Closure, erase: Closure, matches: Closure}> matches: can this source erase for a principal? */
    private array $handlers = [];

    public function __construct(private HoldManager $holds, private Config $config) {}

    /** Principal type of the first model registered without a foreign key. */
    private ?string $primaryType = null;

    /**
     * @param  class-string<Eloquent>  $class  model using HasPersonalData
     * @param  string|null  $foreignKey  column holding the principal id; null = the model is the principal
     * @param  string|null  $for  principal type (class or morph alias) the foreign key points to;
     *                            defaults to the first model registered as a principal
     */
    public function model(string $class, ?string $foreignKey = null, ?string $name = null, ?string $for = null): self
    {
        if (! in_array(HasPersonalData::class, class_uses_recursive($class), true)) {
            throw new InvalidArgumentException("{$class} must use the HasPersonalData trait.");
        }

        $model = new $class;
        // `for:` may be a class name or a morph alias; store the morph alias either way.
        $for = $for !== null && class_exists($for) ? (new $for)->getMorphClass() : $for;
        if ($foreignKey === null) {
            $principalType = $for ?? $model->getMorphClass();
            $this->primaryType ??= $principalType;
        } else {
            $principalType = $for;
        }
        $softDeletes = in_array(SoftDeletes::class, class_uses_recursive($class), true);

        // Only rows for the same kind of principal: User 5 must never match Admin 5.
        // Resolved at use, so a child model may be registered before its principal model.
        $matches = function (PrincipalRef $ref) use ($principalType, $class): bool {
            $type = $principalType ?? $this->primaryType
                ?? throw new LogicException("Sahmati can't tell whose data {$class} holds: register the principal model first "
                    ."(Sahmati::personalData()->model(User::class)) or pass for: when registering {$class}. "
                    .'Without it, access and erasure requests would skip this table.');

            return $ref->type === $type;
        };

        $query = function (PrincipalRef $ref) use ($class, $model, $foreignKey, $softDeletes): Builder {
            $q = $class::query();
            if ($softDeletes) {
                $q->withTrashed();   // soft-deleted rows still hold personal data
            }

            return $q->where($foreignKey ?? $model->getKeyName(), $ref->id);
        };

        if ($name === null && isset($this->handlers[$model->getTable()])) {
            // A second model() on one table (e.g. buyer_id and seller_id) would silently replace
            // the first, and access and erasure would skip the first one's rows.
            throw new InvalidArgumentException("{$class} is already registered as source '{$model->getTable()}'; give this one its own name, e.g. model({$class}::class, '{$foreignKey}', name: '...').");
        }
        $name ??= $model->getTable();

        return $this->add(
            $name,
            matches: $matches,
            export: fn (PrincipalRef $ref) => $matches($ref) ? $query($ref)->lazyById(500)->map->personalDataExport()->values()->all() : [],
            erase: function (PrincipalRef $ref, Closure $isHeld) use ($query, $matches, $softDeletes) {
                if (! $matches($ref)) {
                    return [];
                }
                $done = [];
                foreach ($query($ref)->lazyById(500) as $row) {   // streamed: a person may have many rows
                    $resource = $row->personalDataResource();
                    if ($isHeld($resource)) {
                        continue;
                    }
                    if ($row->shouldDeleteOnErasure() || $this->config->get('sahmati.erasure.mode') === 'delete') {
                        $softDeletes ? $row->forceDelete() : $row->delete();
                    } else {
                        $row->anonymisePersonalData();
                    }
                    $done[] = $resource;
                }

                return $done;
            },
        );
    }

    /**
     * Files in any Laravel disk: local, AWS S3, Google Cloud Storage, Azure Blob, Cloudflare R2, MinIO...
     *
     *   ->storage('avatars', disk: 's3', paths: ['avatars/{id}.jpg', 'uploads/{id}/'])
     *
     * {id} is the person's id; a path ending in "/" means every file under that folder.
     */
    public function storage(string $name, string $disk, array $paths, ?string $for = null): self
    {
        $source = new StorageSource($disk, $paths);
        $matches = $this->typeMatcher($for);

        return $this->add(
            $name,
            matches: $matches,
            export: fn (PrincipalRef $ref) => $matches($ref) ? $source->export($ref) : [],
            erase: fn (PrincipalRef $ref, Closure $isHeld) => $matches($ref) ? $source->erase($ref, $isHeld) : [],
        );
    }

    /**
     * Another system with an HTTP API (CRM, support desk, analytics...).
     *
     *   ->http('crm', export: 'https://crm.example/api/people/{id}', erase: 'https://crm.example/api/people/{id}',
     *          headers: ['Authorization' => 'Bearer '.env('CRM_TOKEN')])
     *
     * Export is a GET returning JSON; erase is a DELETE (or $eraseMethod) and must return 2xx.
     */
    public function http(string $name, ?string $export = null, ?string $erase = null, array $headers = [], string $eraseMethod = 'delete', ?string $for = null): self
    {
        $source = new HttpSource($name, $export, $erase, $headers, $eraseMethod);
        $matches = $this->typeMatcher($for);

        return $this->add(
            $name,
            matches: $erase === null ? fn () => false : $matches,   // export only: erases nothing
            export: fn (PrincipalRef $ref) => $matches($ref) ? $source->export($ref) : [],
            erase: fn (PrincipalRef $ref, Closure $isHeld) => $matches($ref) ? $source->erase($ref, $isHeld) : [],
        );
    }

    /** Matcher for a principal type; null = the app's main principal (first model registered). */
    private function typeMatcher(?string $for): Closure
    {
        $type = $for !== null && class_exists($for) ? (new $for)->getMorphClass() : $for;

        return fn (PrincipalRef $ref) => $ref->type === ($type ?? $this->primaryType ?? $ref->type);
    }

    /**
     * Custom data source (an API, a file store, ...).
     *
     * @param  Closure(PrincipalRef): array  $export
     * @param  Closure(PrincipalRef, Closure(string): bool): list<string>  $erase  returns resources erased.
     *                                                                             Call the second argument for each resource and skip it when it returns true
     *                                                                             (held, or already erased). Must be safe to run again after a failure.
     * @param  string|null  $for  principal type (class or morph alias) this source holds data for; null = any
     */
    public function handler(string $name, Closure $export, Closure $erase, ?string $for = null): self
    {
        $type = $for !== null && class_exists($for) ? (new $for)->getMorphClass() : $for;

        return $this->add($name, $export, $erase, fn (PrincipalRef $ref) => $type === null || $ref->type === $type);
    }

    private function add(string $name, Closure $export, Closure $erase, Closure $matches): self
    {
        $this->handlers[$name] = ['export' => $export, 'erase' => $erase, 'matches' => $matches];

        return $this;
    }

    /**
     * Can any registered source erase this person's data? An erasure no source can carry out
     * (none registered, or none for this principal type) must not be reported as done (R-3).
     */
    public function canErase(PrincipalRef $ref): bool
    {
        foreach ($this->handlers as $h) {
            if (($h['matches'])($ref)) {
                return true;
            }
        }

        return false;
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
     * Erase everything not held and not already erased in this erasure ($generation, H-6),
     * source by source. Throws on the first source that fails; sources already done stay recorded.
     *
     * @return list<string> resources newly erased
     */
    public function erase(PrincipalRef $ref, int $generation, ?string $requestId = null): array
    {
        $done = [];
        foreach ($this->names() as $name) {
            array_push($done, ...$this->eraseSource($name, $ref, $generation, $requestId));
        }

        return $done;
    }

    /**
     * Run one source's erase handler. Resources that are held, or already erased in this erasure
     * ($generation), are skipped (the handler sees them as held); each resource it erases is
     * recorded so this erasure never erases or reports it again. A later erasure (a new
     * generation) erases data that came back. Safe to retry after a failure.
     *
     * @return list<string> resources newly erased
     */
    public function eraseSource(string $name, PrincipalRef $ref, int $generation, ?string $requestId = null): array
    {
        $handler = $this->handlers[$name] ?? throw new InvalidArgumentException("Unknown personal data source '{$name}'.");
        $erased = Erasure::query()->where($ref->columns())->where('generation', $generation)->pluck('resource_hash')->flip();
        // Holds are read once per source, not once per resource (a person with thousands of rows
        // would otherwise cost thousands of queries). A hold added while this runs applies from
        // the next source on; the request's own lock keeps that window short.
        $holds = $this->holds->active($ref);
        $skip = fn (string $resource) => isset($erased[hash('sha256', $resource)]) || $holds->contains(fn ($h) => $h->covers($resource));

        $new = [];
        foreach ((array) ($handler['erase'])($ref, $skip) as $resource) {
            $resource = (string) $resource;
            $inserted = InsertOnce::into(Erasure::query(), $ref->columns() + [
                'id' => (string) Str::ulid(),
                'source' => $name,
                'resource' => $resource,
                'resource_hash' => hash('sha256', $resource),
                'request_id' => $requestId,
                'generation' => $generation,
                'erased_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted) {
                $new[] = $resource;
            }
        }

        return $new;
    }

    /** Has anything been erased for this person yet? */
    public function hasErased(PrincipalRef $ref): bool
    {
        return Erasure::query()->where($ref->columns())->exists();
    }
}
