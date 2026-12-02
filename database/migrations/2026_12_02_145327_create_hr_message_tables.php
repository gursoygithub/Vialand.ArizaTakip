<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kafka bookkeeping for the HR personnel feed: every handled event once
 * (at-least-once delivery repeats messages) and the messages that could
 * not be processed (kept here instead of a DLQ topic).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_inbox_messages', function (Blueprint $table): void {
            $table->uuid('event_id')->primary();
            $table->uuid('personnel_id')->nullable()->index();
            $table->timestamp('occurred_at', 6)->nullable();
            $table->string('outcome', 20);
            $table->timestamp('processed_at')->index();
        });

        Schema::create('hr_failed_messages', function (Blueprint $table): void {
            $table->id();
            $table->string('topic');
            $table->integer('partition')->nullable();
            $table->bigInteger('offset')->nullable();
            $table->string('message_key')->nullable();
            $table->uuid('event_id')->nullable()->index();
            $table->longText('payload')->nullable();
            $table->text('error');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_failed_messages');
        Schema::dropIfExists('hr_inbox_messages');
    }
};
