<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A person is measured on the working time they held the request, kept on
 * the assignment when it ends. Also drops performance columns nothing
 * writes or reads any more.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_assignments', function (Blueprint $table): void {
            $table->unsignedInteger('paused_minutes_at_start')->default(0);
            $table->unsignedInteger('used_minutes')->nullable();
            $table->dropColumn('remaining_ratio_at_start');
        });

        Schema::table('ticket_sla_cycles', function (Blueprint $table): void {
            $table->unsignedInteger('grace_minutes')->default(0);
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->dropColumn(['performance_score', 'current_threshold']);
        });
    }

    public function down(): void
    {
        Schema::table('ticket_assignments', function (Blueprint $table): void {
            $table->dropColumn(['paused_minutes_at_start', 'used_minutes']);
            $table->decimal('remaining_ratio_at_start', 5, 4)->nullable();
        });

        Schema::table('ticket_sla_cycles', function (Blueprint $table): void {
            $table->dropColumn('grace_minutes');
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->decimal('performance_score', 5, 2)->nullable();
            $table->decimal('current_threshold', 5, 2)->nullable();
        });
    }
};
