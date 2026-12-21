<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\ServiceProvider;
use Sahmati\Laravel\Facades\Sahmati;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Tell Sahmati where personal data lives, for access and erasure requests.
        Sahmati::personalData()->model(User::class);
    }
}
