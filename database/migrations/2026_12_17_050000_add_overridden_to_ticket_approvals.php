<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Yönetici müdahalesi": a level decided by somebody holding
 * ticket.approval.override instead of its approvers (e.g. the approver
 * cannot be reached). Kept so it always shows as such.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_approvals', function (Blueprint $table): void {
            $table->boolean('overridden')->default(false)->after('on_behalf_of_employee_id');
        });
    }

    public function down(): void
    {
        Schema::table('ticket_approvals', fn (Blueprint $table) => $table->dropColumn('overridden'));
    }
};
