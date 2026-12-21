<?php

use Illuminate\Support\Facades\Route;
use Sahmati\Laravel\Http\Controllers\ApiController;

// Loaded by Route::sahmatiApi(). JSON API for SPAs and mobile apps.

$ui = config('sahmati.ui');

Route::get(($ui['api_prefix'] ?? 'api/privacy').'/notice/{purpose}', [ApiController::class, 'notice'])
    ->middleware('api')->name('sahmati.api.notice');

Route::middleware($ui['api_middleware'] ?? ['api', 'auth:sanctum'])
    ->prefix($ui['api_prefix'] ?? 'api/privacy')->name('sahmati.api.')->group(function () {
        Route::get('/', [ApiController::class, 'overview'])->name('overview');
        Route::post('consents/{purpose}', [ApiController::class, 'consent'])->name('consent');
        Route::get('history', [ApiController::class, 'history'])->name('history');
        Route::post('requests', [ApiController::class, 'storeRequest'])->name('requests.store')->middleware('throttle:10,1');
        Route::get('requests/{id}', [ApiController::class, 'showRequest'])->name('request');
    });
