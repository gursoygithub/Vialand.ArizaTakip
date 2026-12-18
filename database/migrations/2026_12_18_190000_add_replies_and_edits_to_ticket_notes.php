<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notes become a conversation: a note may answer another (one level), and
 * its author may correct it for a short while. Earlier wordings are kept
 * for the team's supervisor and administrators.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_status_histories', function (Blueprint $table): void {
            $table->foreignId('parent_id')->nullable()->after('note')->constrained('ticket_status_histories')->cascadeOnDelete();
            $table->timestamp('edited_at')->nullable()->after('parent_id');
        });

        Schema::create('ticket_note_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ticket_status_history_id')->constrained('ticket_status_histories')->cascadeOnDelete();
            $table->text('note');
            $table->timestamp('replaced_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_note_revisions');

        Schema::table('ticket_status_histories', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn('edited_at');
        });
    }
};
