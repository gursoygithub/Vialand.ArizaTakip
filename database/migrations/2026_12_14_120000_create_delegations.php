<?php

use App\Services\DelegationService;
use App\Services\SupervisorRoleService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Delegations: somebody hands some of their rights (on some of their teams)
 * to another person for a while. Who may do so at all is a permission given
 * on the Roller screen.
 *
 * Also gives the "Ekip Amiri" role the team performance report: supervisors
 * were meant to see their own teams' figures, but the role never held the
 * page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delegations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grantor_user_id')->constrained('users');
            $table->foreignId('delegate_employee_id')->constrained('employees');
            $table->json('rights');
            $table->string('notify_mode', 10)->default('grantor');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->string('note', 500)->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['delegate_employee_id', 'revoked_at']);
        });

        Schema::create('delegation_team', function (Blueprint $table): void {
            $table->foreignId('delegation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->primary(['delegation_id', 'team_id']);
        });

        Schema::table('ticket_status_histories', function (Blueprint $table): void {
            $table->foreignId('on_behalf_of_user_id')->nullable()->constrained('users');
        });

        Permission::findOrCreate(DelegationService::PERMISSION_GRANT, 'web');
        Permission::findOrCreate('page_TeamPerformanceReport', 'web');

        if (($role = Role::query()->where('name', SupervisorRoleService::ROLE)->first()) !== null) {
            $role->givePermissionTo('page_TeamPerformanceReport');
        }

        Role::query()->where('name', 'super_admin')->first()?->givePermissionTo(DelegationService::PERMISSION_GRANT);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('ticket_status_histories', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('on_behalf_of_user_id');
        });
        Schema::dropIfExists('delegation_team');
        Schema::dropIfExists('delegations');
    }
};
