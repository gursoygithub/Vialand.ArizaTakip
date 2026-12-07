<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Resolve topics belong to the request type, not to a team: every team of
 * a type resolves with the same list, managed in one place. Team topics
 * move to their team's type (same name in a type is merged) and requests
 * keep their topic.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_topics', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ticket_type_id')->constrained('ticket_types')->cascadeOnDelete();
            $table->string('name', 100);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['ticket_type_id', 'is_active']);
        });

        $map = $this->copyTopics();

        $this->dropTopicForeignKey();

        foreach ($map as $old => $new) {
            DB::table('tickets')->where('topic_id', $old)->update(['topic_id' => $new]);
        }

        DB::table('tickets')->whereNotNull('topic_id')->whereNotIn('topic_id', DB::table('ticket_topics')->select('id'))->update(['topic_id' => null]);

        Schema::table('tickets', function (Blueprint $table): void {
            $table->foreign('topic_id')->references('id')->on('ticket_topics')->nullOnDelete();
        });

        Schema::dropIfExists('team_topics');
    }

    public function down(): void
    {
        // One-way: topics now live on the request type.
    }

    /**
     * @return array<int, int> old team topic id => new type topic id
     */
    private function copyTopics(): array
    {
        if (! Schema::hasTable('team_topics')) {
            return [];
        }

        $map = [];
        $byName = [];

        $rows = DB::table('team_topics')
            ->join('teams', 'teams.id', '=', 'team_topics.team_id')
            ->orderBy('team_topics.deleted_at')
            ->orderBy('team_topics.sort_order')
            ->orderBy('team_topics.id')
            ->get(['team_topics.*', 'teams.ticket_type_id']);

        foreach ($rows as $row) {
            if ($row->ticket_type_id === null) {
                continue;
            }

            $key = $row->ticket_type_id.'|'.Str::lower(trim($row->name));

            $byName[$key] ??= DB::table('ticket_topics')->insertGetId([
                'ticket_type_id' => $row->ticket_type_id,
                'name' => $row->name,
                'is_active' => $row->is_active,
                'sort_order' => $row->sort_order,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
                'deleted_at' => $row->deleted_at,
            ]);

            $map[(int) $row->id] = $byName[$key];
        }

        return $map;
    }

    private function dropTopicForeignKey(): void
    {
        $keys = collect(Schema::getForeignKeys('tickets'))->filter(fn (array $key): bool => $key['columns'] === ['topic_id']);

        Schema::table('tickets', function (Blueprint $table) use ($keys): void {
            foreach ($keys as $key) {
                filled($key['name'] ?? null) ? $table->dropForeign($key['name']) : $table->dropForeign(['topic_id']);
            }
        });
    }
};
