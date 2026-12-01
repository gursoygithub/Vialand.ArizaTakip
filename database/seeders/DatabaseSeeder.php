<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * A fresh install: roles and permissions, then the system administrator.
 * Personnel comes from the HR sync, everything else is set up in the panel.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            PermissionSeeder::class,
            InitSeeder::class,
        ]);
    }
}
