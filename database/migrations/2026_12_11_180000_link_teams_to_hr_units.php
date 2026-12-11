<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HR's organization units, and teams that take their members from them.
 * A member added by hand ("manual") is never touched by the sync.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_units', function (Blueprint $table): void {
            $table->id();
            $table->uuid('node_id')->unique();
            $table->uuid('parent_node_id')->nullable()->index();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->dateTime('hr_event_at', 6);
            $table->timestamps();
        });

        Schema::create('team_org_units', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('org_unit_id')->constrained('org_units')->cascadeOnDelete();
            $table->unique(['team_id', 'org_unit_id']);
        });

        Schema::table('teams', function (Blueprint $table): void {
            $table->boolean('include_sub_units')->default(false);
        });

        Schema::table('team_members', function (Blueprint $table): void {
            $table->string('source', 10)->default('manual');
        });
    }

    public function down(): void
    {
        Schema::table('team_members', fn (Blueprint $table) => $table->dropColumn('source'));
        Schema::table('teams', fn (Blueprint $table) => $table->dropColumn('include_sub_units'));
        Schema::dropIfExists('team_org_units');
        Schema::dropIfExists('org_units');
    }
};
