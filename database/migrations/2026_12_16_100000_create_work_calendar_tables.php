<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GYS.HR's work calendar per person and company (hr.work-calendar.changed.v1)
 * and the pauses of SLA cycles as periods, so a person's time can be
 * counted on their own working hours.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_calendar_states', function (Blueprint $table): void {
            $table->id();
            $table->uuid('personnel_id');
            $table->uuid('company_external_id');
            $table->unsignedBigInteger('calendar_version');
            $table->string('time_zone', 64);
            $table->uuid('employment_id')->nullable();
            $table->timestamps();
            $table->unique(['personnel_id', 'company_external_id']);
        });

        Schema::create('work_calendar_days', function (Blueprint $table): void {
            $table->id();
            $table->uuid('personnel_id');
            $table->uuid('company_external_id');
            $table->date('date');
            $table->boolean('is_working_day');
            $table->boolean('is_on_leave');
            $table->boolean('is_holiday');
            $table->string('shift_name', 100)->nullable();
            $table->string('shift_start', 5)->nullable();
            $table->string('shift_end', 5)->nullable();
            $table->unique(['personnel_id', 'company_external_id', 'date'], 'work_calendar_days_person_date');
        });

        // Interval instants in UTC, already resolved over midnight.
        Schema::create('work_calendar_intervals', function (Blueprint $table): void {
            $table->id();
            $table->uuid('personnel_id');
            $table->uuid('company_external_id');
            $table->date('date');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('type', 20);
            $table->index(['personnel_id', 'company_external_id', 'starts_at'], 'work_calendar_intervals_person_start');
            $table->index(['personnel_id', 'company_external_id', 'date'], 'work_calendar_intervals_person_date');
        });

        Schema::create('ticket_sla_pauses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ticket_sla_cycle_id')->constrained('ticket_sla_cycles')->cascadeOnDelete();
            $table->string('kind', 20);
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->index(['ticket_sla_cycle_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_sla_pauses');
        Schema::dropIfExists('work_calendar_intervals');
        Schema::dropIfExists('work_calendar_days');
        Schema::dropIfExists('work_calendar_states');
    }
};
