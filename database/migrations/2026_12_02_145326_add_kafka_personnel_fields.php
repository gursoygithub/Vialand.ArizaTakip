<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Personnel from GYS.HR over Kafka: one row per person (personnelId), the
 * Keycloak account link (userId = Keycloak sub) and the HR snapshot. No TC
 * kimlik no is published, so the column may stay empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->string('tc_no', 11)->nullable()->change();
            $table->uuid('personnel_id')->nullable()->unique()->after('employee_id');
            $table->uuid('keycloak_sub')->nullable()->index()->after('personnel_id');
            $table->string('registration_number')->nullable()->after('keycloak_sub');
            $table->string('department')->nullable()->after('profession');
            $table->date('exit_date')->nullable()->after('department');
            $table->json('employments')->nullable()->after('exit_date');
            $table->json('organization_assignments')->nullable()->after('employments');
            $table->timestamp('hr_event_at', 6)->nullable()->after('organization_assignments');
        });

        Schema::table('companies', function (Blueprint $table): void {
            $table->uuid('external_id')->nullable()->unique()->after('id');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->dropUnique(['external_id']);
            $table->dropColumn('external_id');
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->dropUnique(['personnel_id']);
            $table->dropIndex(['keycloak_sub']);
            $table->dropColumn(['personnel_id', 'keycloak_sub', 'registration_number', 'department', 'exit_date', 'employments', 'organization_assignments', 'hr_event_at']);
        });
    }
};
