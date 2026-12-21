<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every screen joins a person's HR records by this column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', fn (Blueprint $table) => $table->index('tc_no'));
    }

    public function down(): void
    {
        Schema::table('employees', fn (Blueprint $table) => $table->dropIndex(['tc_no']));
    }
};
