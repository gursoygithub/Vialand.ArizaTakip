<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

/**
 * TC numbers and password hashes were written to the change history before
 * the models left them out: removed once, on every site, by the deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('activity_log')) {
            Artisan::call('activitylog:scrub');
        }
    }

    public function down(): void
    {
        // What was removed is not put back.
    }
};
