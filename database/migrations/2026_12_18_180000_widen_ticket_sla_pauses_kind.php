<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "awaiting_confirmation" (21 characters) did not fit the 20 of the
 * column: on MySQL marking a request resolved failed. Same width as
 * ticket_status_histories.kind.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_sla_pauses', function (Blueprint $table): void {
            $table->string('kind', 32)->change();
        });
    }

    public function down(): void
    {
        Schema::table('ticket_sla_pauses', function (Blueprint $table): void {
            $table->string('kind', 20)->change();
        });
    }
};
