<?php

use Illuminate\Support\Facades\Route;
use Sahmati\Laravel\Http\Controllers\AdminController;
use Sahmati\Laravel\Http\Controllers\PrivacyCentreController;

// Loaded by Route::sahmati(). Change paths and middleware in config('sahmati.ui').

$ui = config('sahmati.ui');
// Rate limits from config('sahmati.ui.throttle'): any middleware string (e.g. a named limiter,
// 'throttle:sahmati-banner'), or null for none. Laravel's limiter uses the cache store, so it is
// shared across servers when the cache is.
$throttle = fn (string $bucket) => array_filter([($ui['throttle'] ?? [])[$bucket] ?? null]);

Route::middleware($ui['middleware'] ?? ['web'])->name('sahmati.')->group(function () use ($ui, $throttle) {
    $prefix = $ui['prefix'] ?? 'privacy';

    // Public
    Route::get("{$prefix}/notice", [PrivacyCentreController::class, 'notice'])->name('notice');
    Route::post("{$prefix}/banner", [PrivacyCentreController::class, 'banner'])->name('banner')->middleware($throttle('banner'));

    // Signed-in person
    Route::middleware($ui['auth_middleware'] ?? ['auth'])->prefix($prefix)->group(function () use ($throttle) {
        Route::get('/', [PrivacyCentreController::class, 'index'])->name('privacy');
        Route::post('consents/{purpose}', [PrivacyCentreController::class, 'consent'])->name('consent')->middleware($throttle('consents'));
        Route::post('requests', [PrivacyCentreController::class, 'storeRequest'])->name('requests.store')->middleware($throttle('requests'));
        Route::get('requests/{id}/download', [PrivacyCentreController::class, 'download'])->name('requests.download');
    });

    // Staff
    Route::middleware([...($ui['auth_middleware'] ?? ['auth']), 'can:'.($ui['admin_gate'] ?? 'sahmati.admin')])
        ->prefix($ui['admin_prefix'] ?? 'privacy-admin')->name('admin.')->group(function () {
            Route::get('/', [AdminController::class, 'index'])->name('index');
            Route::get('requests/{id}', [AdminController::class, 'showRequest'])->name('request');
            Route::post('requests/{id}/complete', [AdminController::class, 'completeRequest'])->name('request.complete');
            Route::post('requests/{id}/reject', [AdminController::class, 'rejectRequest'])->name('request.reject');
            Route::get('breaches', [AdminController::class, 'breaches'])->name('breaches');
            Route::post('breaches', [AdminController::class, 'storeBreach'])->name('breaches.store');
            Route::get('breaches/{id}', [AdminController::class, 'showBreach'])->name('breach');
            Route::post('breaches/{id}', [AdminController::class, 'updateBreach'])->name('breach.update');
            Route::get('processors', [AdminController::class, 'processors'])->name('processors');
            Route::post('processors/retry', [AdminController::class, 'retryProcessors'])->name('processors.retry');
        });
});
