<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The grantor of a delegation is a person (HR record), not a panel account:
 * managers can then act for a supervisor who never logged in. Who entered
 * the delegation is kept apart. History rows name the supervisor acted for
 * the same way.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delegations', function (Blueprint $table): void {
            $table->foreignId('grantor_employee_id')->nullable()->after('id')->constrained('employees');
            $table->foreignId('created_by_user_id')->nullable()->after('grantor_employee_id')->constrained('users');
        });

        foreach (DB::table('delegations')->get(['id', 'grantor_user_id']) as $row) {
            DB::table('delegations')->where('id', $row->id)->update([
                'grantor_employee_id' => User::query()->find($row->grantor_user_id)?->employee?->id,
                'created_by_user_id' => $row->grantor_user_id,
            ]);
        }

        // A grantor without an HR record cannot stand behind anything.
        DB::table('delegations')->whereNull('grantor_employee_id')->delete();

        Schema::table('delegations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('grantor_user_id');
        });

        Schema::table('ticket_status_histories', function (Blueprint $table): void {
            $table->foreignId('on_behalf_of_employee_id')->nullable()->constrained('employees');
        });

        foreach (DB::table('ticket_status_histories')->whereNotNull('on_behalf_of_user_id')->get(['id', 'on_behalf_of_user_id']) as $row) {
            DB::table('ticket_status_histories')->where('id', $row->id)
                ->update(['on_behalf_of_employee_id' => User::query()->find($row->on_behalf_of_user_id)?->employee?->id]);
        }

        Schema::table('ticket_status_histories', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('on_behalf_of_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('ticket_status_histories', function (Blueprint $table): void {
            $table->foreignId('on_behalf_of_user_id')->nullable()->constrained('users');
            $table->dropConstrainedForeignId('on_behalf_of_employee_id');
        });

        Schema::table('delegations', function (Blueprint $table): void {
            $table->foreignId('grantor_user_id')->nullable()->constrained('users');
            $table->dropConstrainedForeignId('created_by_user_id');
            $table->dropConstrainedForeignId('grantor_employee_id');
        });
    }
};
