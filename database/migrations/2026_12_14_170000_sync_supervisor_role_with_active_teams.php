<?php

use App\Services\SupervisorRoleService;
use Illuminate\Database\Migrations\Migration;

/**
 * The "Ekip Amiri" role now follows active teams only: supervisors of teams
 * that were switched off lose it.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(SupervisorRoleService::class)->syncAll();
    }

    public function down(): void {}
};
