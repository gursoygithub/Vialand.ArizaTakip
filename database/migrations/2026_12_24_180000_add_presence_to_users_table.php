<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Last sign-in and last sight of each account (App\Services\UserPresence).
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->string('last_seen_via', 10)->nullable();
            $table->timestamp('online_until')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['last_seen_at']);
            $table->dropIndex(['online_until']);
            $table->dropColumn(['last_login_at', 'last_seen_at', 'last_seen_via', 'online_until']);
        });
    }
};
