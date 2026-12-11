<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Browser and phone push tokens belong to different Firebase projects and
 * get different messages; the first-response warning goes out once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fcm_tokens', function (Blueprint $table): void {
            $table->string('channel', 10)->default('web')->index();
            $table->string('platform', 10)->nullable();
        });

        Schema::table('ticket_sla_cycles', function (Blueprint $table): void {
            $table->timestamp('response_warning_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fcm_tokens', function (Blueprint $table): void {
            $table->dropIndex(['channel']);
            $table->dropColumn(['channel', 'platform']);
        });

        Schema::table('ticket_sla_cycles', function (Blueprint $table): void {
            $table->dropColumn('response_warning_sent_at');
        });
    }
};
