<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A request keeps the names of the fields it was opened with, so they stay
 * readable after a field leaves its type. Existing requests take the names
 * their type still knows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->json('custom_field_labels')->nullable()->after('custom_fields');
        });

        DB::table('ticket_types')->whereNotNull('form_fields')->orderBy('id')->each(function (object $type): void {
            $labels = collect(json_decode((string) $type->form_fields, true) ?: [])->pluck('label', 'key')->filter()->all();

            if ($labels === []) {
                return;
            }

            DB::table('tickets')->where('ticket_type_id', $type->id)->whereNotNull('custom_fields')->orderBy('id')
                ->each(function (object $ticket) use ($labels): void {
                    $own = array_intersect_key($labels, json_decode((string) $ticket->custom_fields, true) ?: []);

                    if ($own !== []) {
                        DB::table('tickets')->where('id', $ticket->id)->update(['custom_field_labels' => json_encode($own, JSON_UNESCAPED_UNICODE)]);
                    }
                });
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropColumn('custom_field_labels');
        });
    }
};
