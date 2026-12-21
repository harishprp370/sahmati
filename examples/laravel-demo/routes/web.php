<?php

use App\Http\Controllers\PrivacyController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PrivacyController::class, 'home']);
Route::post('/signup', [PrivacyController::class, 'signup']);
Route::get('/as/{user}', [PrivacyController::class, 'switchUser']);   // demo only: no passwords

Route::middleware('auth')->group(function () {
    Route::get('/privacy', [PrivacyController::class, 'privacy']);
    Route::post('/privacy/consents/{purpose}', [PrivacyController::class, 'updateConsent']);
    Route::post('/privacy/requests', [PrivacyController::class, 'openRequest']);
    Route::get('/privacy/requests/{dataRequest}/download', [PrivacyController::class, 'download']);

    // Only reachable with marketing consent.
    Route::get('/newsletter', [PrivacyController::class, 'newsletter'])->middleware('sahmati.consent:marketing');
});

// Demo staff page (no access control: demo only).
Route::get('/admin', [PrivacyController::class, 'admin']);
Route::post('/admin/requests/{dataRequest}/complete', [PrivacyController::class, 'completeRequest']);
Route::post('/admin/requests/{dataRequest}/reject', [PrivacyController::class, 'rejectRequest']);
Route::post('/admin/breaches', [PrivacyController::class, 'recordBreach']);
