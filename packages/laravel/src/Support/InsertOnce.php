<?php

namespace Sahmati\Laravel\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Insert a row guarded by a unique index; false if it already exists.
 *
 * Unlike insertOrIgnore(), only a unique-key violation counts as "already there": MySQL's
 * INSERT IGNORE and SQLite's INSERT OR IGNORE also swallow NOT NULL and length errors
 * (review 2.2). The insert runs in a savepoint, so a duplicate does not abort an outer
 * Postgres transaction.
 */
final class InsertOnce
{
    /** @param  Builder<*>  $query */
    public static function into(Builder $query, array $row): bool
    {
        try {
            $query->getConnection()->transaction(fn () => $query->insert($row));

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }
}
