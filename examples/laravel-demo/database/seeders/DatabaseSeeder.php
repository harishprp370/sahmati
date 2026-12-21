<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Sahmati\Laravel\Facades\Sahmati;

class DatabaseSeeder extends Seeder
{
    /** Sync purposes and publish the first notice. */
    public function run(): void
    {
        Sahmati::purposes()->sync();

        if (Sahmati::notices()->current('marketing') === null) {
            Sahmati::notices()->publish(['account', 'analytics', 'marketing']);
        }
    }
}
