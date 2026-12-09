<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * A fresh install: roles and permissions, the system administrator and
 * the official holidays.
 * Personnel comes from the HR sync, everything else is set up in the panel.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            PermissionSeeder::class,
            InitSeeder::class,
            HolidaySeeder::class,
        ]);
    }
}
