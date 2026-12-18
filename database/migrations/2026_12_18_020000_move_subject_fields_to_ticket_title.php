<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The subject is now every request's own field (tickets.title). A type's
 * own "Konu" / "Başlık" text field (or the one marked as title) is moved
 * there: its values become the requests' subject, the field leaves the type.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('ticket_types')->whereNotNull('form_fields')->orderBy('id')->each(function (object $type): void {
            $fields = json_decode((string) $type->form_fields, true);

            if (! is_array($fields)) {
                return;
            }

            $index = collect($fields)->search(fn ($field): bool => is_array($field) && ($field['type'] ?? null) === 'text' && (
                ! empty($field['is_title'])
                || in_array(mb_strtolower(trim((string) ($field['label'] ?? '')), 'UTF-8'), ['konu', 'başlık', 'baslik'], true)
            ));

            if ($index === false || blank($fields[$index]['key'] ?? null)) {
                return;
            }

            $key = $fields[$index]['key'];

            DB::table('tickets')->where('ticket_type_id', $type->id)->whereNotNull('custom_fields')->orderBy('id')
                ->each(function (object $ticket) use ($key): void {
                    $values = json_decode((string) $ticket->custom_fields, true);

                    if (! is_array($values) || ! array_key_exists($key, $values)) {
                        return;
                    }

                    $subject = is_scalar($values[$key]) ? trim((string) $values[$key]) : '';
                    unset($values[$key]);

                    DB::table('tickets')->where('id', $ticket->id)->update(array_filter([
                        'custom_fields' => $values === [] ? null : json_encode($values, JSON_UNESCAPED_UNICODE),
                        'title' => blank($ticket->title) && $subject !== '' ? mb_substr($subject, 0, 255) : null,
                    ], fn ($value, string $column): bool => $column === 'custom_fields' || $value !== null, ARRAY_FILTER_USE_BOTH));
                });

            array_splice($fields, $index, 1);
            DB::table('ticket_types')->where('id', $type->id)->update(['form_fields' => json_encode(array_values($fields), JSON_UNESCAPED_UNICODE)]);
        });
    }

    public function down(): void
    {
        // The subject stays on the request; the old field is not brought back.
    }
};
