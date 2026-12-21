<?php

use App\Http\Controllers\DemoController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DemoController::class, 'home'])->name('login');   // demo: sign-up doubles as "login"
Route::post('/signup', [DemoController::class, 'signup']);
Route::get('/as/{user}', [DemoController::class, 'switchUser']);     // demo only: no passwords

// Only reachable with marketing consent.
Route::get('/newsletter', [DemoController::class, 'newsletter'])->middleware(['auth', 'sahmati.consent:marketing']);

// Sahmati's ready-made screens: /privacy, /privacy/notice, /privacy-admin
Route::sahmati();

// Sahmati JSON API at /api/privacy (session auth in this demo; use Sanctum in real apps)
Route::sahmatiApi();
