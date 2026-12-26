<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * No screen shows the TC kimlik no, so a right to see it promised
     * something that does not exist.
     */
    public function up(): void
    {
        DB::table('permissions')->where('name', 'view_tc_no')->delete();
    }

    public function down(): void
    {
        // PermissionSeeder decides which rights exist.
    }
};
