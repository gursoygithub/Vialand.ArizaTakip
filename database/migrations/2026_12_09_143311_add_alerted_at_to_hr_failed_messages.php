<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the administrators were told about a failed HR message, so each one
 * is reported once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_failed_messages', function (Blueprint $table): void {
            $table->timestamp('alerted_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('hr_failed_messages', function (Blueprint $table): void {
            $table->dropIndex(['alerted_at']);
            $table->dropColumn('alerted_at');
        });
    }
};
