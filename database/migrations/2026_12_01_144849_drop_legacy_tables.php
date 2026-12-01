<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The old (pre-team) request system is gone from the code; its tables held
 * only test data. One-way: nothing is rebuilt on rollback.
 */
return new class extends Migration
{
    /** Child tables first. */
    private const TABLES = [
        'employee_sla_policies',
        'sla_policies',
        'group_members',
        'groups',
        'subcontractor_employees',
        'subcontractors',
        'technicians',
        'units',
    ];

    public function up(): void
    {
        $legacyColumns = array_values(array_filter(['group_id', 'unit_id'], fn (string $column): bool => Schema::hasColumn('tickets', $column)));

        if ($legacyColumns !== []) {
            $foreignKeys = collect(Schema::getForeignKeys('tickets'))
                ->filter(fn (array $key): bool => count(array_intersect($key['columns'], $legacyColumns)) > 0);

            Schema::table('tickets', function (Blueprint $table) use ($foreignKeys): void {
                foreach ($foreignKeys as $key) {
                    filled($key['name'] ?? null) ? $table->dropForeign($key['name']) : $table->dropForeign($key['columns']);
                }
            });

            Schema::table('tickets', function (Blueprint $table) use ($legacyColumns): void {
                $table->dropColumn($legacyColumns);
            });
        }

        Schema::disableForeignKeyConstraints();

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        Schema::enableForeignKeyConstraints();
    }

    public function down(): void
    {
        //
    }
};
