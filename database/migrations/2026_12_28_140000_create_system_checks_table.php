<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Last result of everything App\Services\SystemHealth watches: one row
     * per check, no history.
     */
    public function up(): void
    {
        Schema::create('system_checks', function (Blueprint $table): void {
            $table->string('name', 50)->primary();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->string('last_error', 500)->nullable();
            // Told on the bell / by mail about the problem that is open now.
            $table->timestamp('alerted_at')->nullable();
            $table->timestamp('mailed_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_checks');
    }
};
