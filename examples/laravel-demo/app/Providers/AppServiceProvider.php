<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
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

        // Who may use the staff console at /privacy-admin. Demo: everyone signed in.
        // Real apps: fn (User $user) => $user->is_admin
        Gate::define('sahmati.admin', fn (User $user) => true);
    }
}
