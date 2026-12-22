<?php

namespace Sahmati\Laravel\Connectors;

use Closure;
use Illuminate\Support\Facades\Storage;
use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Personal data kept as files on a Laravel disk. Works with every filesystem driver,
 * so S3, GCS, Azure Blob, R2 and MinIO only need the disk configured in config/filesystems.php.
 */
class StorageSource
{
    /** @param list<string> $paths templates with {id} and {type} */
    public function __construct(private string $disk, private array $paths) {}

    /** @return list<array{resource: string, path: string, size: int|null, last_modified: string|null}> */
    public function export(PrincipalRef $ref): array
    {
        $fs = Storage::disk($this->disk);

        return array_map(fn (string $path) => [
            'resource' => $this->resource($path),
            'path' => $path,
            'size' => rescue(fn () => $fs->size($path), null, false),
            'last_modified' => rescue(fn () => gmdate('Y-m-d\TH:i:s\Z', $fs->lastModified($path)), null, false),
        ], $this->files($ref));
    }

    /** @return list<string> resources deleted */
    public function erase(PrincipalRef $ref, Closure $isHeld): array
    {
        $fs = Storage::disk($this->disk);
        $done = [];

        foreach ($this->files($ref) as $path) {
            $resource = $this->resource($path);
            if ($isHeld($resource)) {
                continue;
            }
            if ($fs->delete($path)) {
                $done[] = $resource;
            }
        }

        return $done;
    }

    /** @return list<string> */
    public function files(PrincipalRef $ref): array
    {
        $fs = Storage::disk($this->disk);
        $files = [];

        foreach ($this->paths as $template) {
            $path = $this->expand($template, $ref);
            if (str_ends_with($path, '/')) {
                array_push($files, ...$fs->allFiles(rtrim($path, '/')));
            } elseif ($fs->exists($path)) {
                $files[] = $path;
            }
        }

        return array_values(array_unique($files));
    }

    /** Resource name used in holds: "disk:s3/avatars/5.jpg". */
    public function resource(string $path): string
    {
        return "disk:{$this->disk}/{$path}";
    }

    private function expand(string $template, PrincipalRef $ref): string
    {
        // Ids go into paths. Only plain ids: an empty id, "." or ".." would point at the folder
        // that holds everyone's files, and separators could climb out of it.
        $id = $ref->id;
        if (preg_match('/\A[A-Za-z0-9_@+.-]{1,191}\z/', $id) !== 1 || trim($id, '.') === '') {
            throw new \InvalidArgumentException("Principal id '{$id}' can't be used in a storage path: use letters, digits and _ @ + . - only.");
        }

        return strtr($template, ['{id}' => $id, '{type}' => str_replace(['/', '\\'], '_', class_basename($ref->type))]);
    }
}
