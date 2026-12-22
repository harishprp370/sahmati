<?php

use Illuminate\Support\Facades\Route;
use Sahmati\Laravel\Http\Controllers\ApiController;

// Loaded by Route::sahmatiApi(). JSON API for SPAs and mobile apps.

$ui = config('sahmati.ui');
// Rate limits from config('sahmati.ui.throttle'): any middleware string (e.g. a named limiter,
// 'throttle:sahmati-banner'), or null for none. Laravel's limiter uses the cache store, so it is
// shared across servers when the cache is.
$throttle = fn (string $bucket) => array_filter([($ui['throttle'] ?? [])[$bucket] ?? null]);

Route::get(($ui['api_prefix'] ?? 'api/privacy').'/notice/{purpose}', [ApiController::class, 'notice'])
    ->middleware(['api', 'cache.headers:no_store;private'])->name('sahmati.api.notice');

// Banner works for guests too (visitor cookie), so it uses the web middleware (session, cookies, CSRF).
Route::middleware([...(array) ($ui['middleware'] ?? ['web']), 'cache.headers:no_store;private'])->prefix($ui['api_prefix'] ?? 'api/privacy')->name('sahmati.api.')->group(function () use ($throttle) {
    Route::get('banner', [ApiController::class, 'banner'])->name('banner')->middleware($throttle('reads'));
    Route::post('banner', [ApiController::class, 'storeBanner'])->name('banner.store')->middleware($throttle('banner'));
});

Route::middleware([...(array) ($ui['api_middleware'] ?? ['api', 'auth:sanctum']), 'cache.headers:no_store;private'])
    ->prefix($ui['api_prefix'] ?? 'api/privacy')->name('sahmati.api.')->group(function () use ($throttle) {
        Route::get('/', [ApiController::class, 'overview'])->name('overview');
        Route::post('consents/{purpose}', [ApiController::class, 'consent'])->name('consent')->middleware($throttle('consents'));
        Route::get('history', [ApiController::class, 'history'])->name('history');
        Route::post('requests', [ApiController::class, 'storeRequest'])->name('requests.store')->middleware($throttle('requests'));
        Route::get('requests/{id}', [ApiController::class, 'showRequest'])->name('request');
    });
