<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How many tries in a row have failed; a success sets it back to 0.
     */
    public function up(): void
    {
        Schema::table('system_checks', function (Blueprint $table): void {
            $table->unsignedInteger('failures')->default(0)->after('last_error');
        });
    }

    public function down(): void
    {
        Schema::table('system_checks', function (Blueprint $table): void {
            $table->dropColumn('failures');
        });
    }
};
