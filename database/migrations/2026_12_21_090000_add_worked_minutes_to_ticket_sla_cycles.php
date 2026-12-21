<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Working minutes the team needed, kept when the request is resolved.
 * Worked out later it would follow today's members and shifts, and HR's
 * calendar days are only kept for 180 days: a past month would change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_sla_cycles', function (Blueprint $table): void {
            $table->unsignedInteger('worked_minutes')->nullable()->after('paused_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('ticket_sla_cycles', function (Blueprint $table): void {
            $table->dropColumn('worked_minutes');
        });
    }
};
