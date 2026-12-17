<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * History rows that are neither a status change nor a note: CC people
 * added or removed while the request runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_status_histories', function (Blueprint $table): void {
            $table->string('kind', 32)->nullable()->after('note');
        });
    }

    public function down(): void
    {
        Schema::table('ticket_status_histories', function (Blueprint $table): void {
            $table->dropColumn('kind');
        });
    }
};
