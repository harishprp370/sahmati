<?php

namespace Sahmati\Laravel\Http;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Rate limits for Sahmati's routes, one counter per bucket and per person (user id, or IP for
 * guests). Laravel's plain `throttle:N,1` keys on the user or IP only, so page views would use
 * up the budget for withdrawing consent; these named limiters keep the buckets apart.
 *
 * `sahmati.ui.throttle.<bucket>` may be a number (per minute), null (no limit), or any other
 * middleware string. `throttle:N,1` from a config published by 0.1/0.2 is read as N.
 *
 * @internal
 */
final class Throttle
{
    public const DEFAULTS = ['requests' => 10, 'banner' => 30, 'consents' => 30, 'reads' => 120];

    public static function register(): void
    {
        foreach (array_keys(self::DEFAULTS) as $bucket) {
            RateLimiter::for("sahmati-{$bucket}", function (Request $request) use ($bucket) {
                $who = $request->user()?->getAuthIdentifier();

                return Limit::perMinute(self::perMinute($bucket) ?? PHP_INT_MAX)
                    ->by($bucket.'|'.($who !== null ? 'user:'.$who : 'ip:'.$request->ip()));
            });
        }
    }

    /** @return list<string> middleware for a route in this bucket */
    public static function middleware(string $bucket): array
    {
        $value = self::setting($bucket);
        if ($value === null) {
            return [];
        }
        if (is_string($value) && self::legacy($value) === null) {
            return [$value];   // the app's own middleware, e.g. its own named limiter
        }

        return ["throttle:sahmati-{$bucket}"];
    }

    private static function perMinute(string $bucket): ?int
    {
        $value = self::setting($bucket);

        return match (true) {
            $value === null => null,
            is_numeric($value) => max(1, (int) $value),
            is_string($value) => self::legacy($value) ?? self::DEFAULTS[$bucket],
            default => self::DEFAULTS[$bucket],
        };
    }

    private static function setting(string $bucket): mixed
    {
        $throttle = (array) config('sahmati.ui.throttle', []);

        return array_key_exists($bucket, $throttle) ? $throttle[$bucket] : self::DEFAULTS[$bucket];
    }

    /** "throttle:30,1" (per minute) from older configs → 30. */
    private static function legacy(string $value): ?int
    {
        return preg_match('/\Athrottle:(\d+),1\z/', $value, $m) === 1 ? (int) $m[1] : null;
    }
}
