<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Types already asking for a "Konu" / "Başlık" text get that field marked
 * as the request title (shown at the top of the request page). A type that
 * already has a title field is left as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('ticket_types')->whereNotNull('form_fields')->orderBy('id')->each(function (object $type): void {
            $fields = json_decode((string) $type->form_fields, true);

            if (! is_array($fields) || collect($fields)->contains(fn ($field): bool => ! empty($field['is_title']))) {
                return;
            }

            foreach ($fields as $index => $field) {
                $label = mb_strtolower(trim((string) ($field['label'] ?? '')), 'UTF-8');

                if (($field['type'] ?? null) === 'text' && in_array($label, ['konu', 'başlık', 'baslik'], true)) {
                    $fields[$index]['is_title'] = true;
                    DB::table('ticket_types')->where('id', $type->id)->update(['form_fields' => json_encode($fields, JSON_UNESCAPED_UNICODE)]);

                    return;
                }
            }
        });
    }

    public function down(): void
    {
        // The mark is harmless; nothing to undo.
    }
};
