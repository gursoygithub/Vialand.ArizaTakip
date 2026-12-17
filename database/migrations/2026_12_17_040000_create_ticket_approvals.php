<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Manager approval before a request reaches its team: the type (and the
 * topic picked) sets how many levels it needs; each level is one row with
 * the people who may decide it (HR managers, else the fallback approvers,
 * else the administrators).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_types', function (Blueprint $table): void {
            $table->unsignedTinyInteger('approval_levels')->default(0)->after('cc_required');
        });

        Schema::table('tickets', function (Blueprint $table): void {
            $table->unsignedTinyInteger('approval_levels')->default(0)->after('custom_fields');
        });

        Schema::create('ticket_approvals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->cascadeOnDelete();
            $table->unsignedTinyInteger('level');
            $table->string('status', 20)->default('pending');
            $table->string('source', 20);
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('on_behalf_of_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->text('note')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();

            $table->unique(['ticket_id', 'level']);
            $table->index('status');
        });

        Schema::create('ticket_approval_candidates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ticket_approval_id')->constrained('ticket_approvals')->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();

            $table->index('employee_id');
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_approval_candidates');
        Schema::dropIfExists('ticket_approvals');
        Schema::table('tickets', fn (Blueprint $table) => $table->dropColumn('approval_levels'));
        Schema::table('ticket_types', fn (Blueprint $table) => $table->dropColumn('approval_levels'));
    }
};
