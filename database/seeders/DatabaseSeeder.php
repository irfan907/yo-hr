<?php

namespace Database\Seeders;

use App\Models\BusinessSetting;
use Illuminate\Database\Seeder;

/**
 * Only what a new copy needs, so it is safe on the live copy too: php artisan db:seed
 * The owner login comes from php artisan owner:create, and made-up data from DemoSeeder.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Saves the starting settings, or changes nothing if settings are already saved.
        BusinessSetting::current()->save();
    }
}
