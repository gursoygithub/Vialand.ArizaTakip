<?php

use App\Support\HrPayloadMask;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Broken HR messages kept before HrPayloadMask may hold TC numbers: masked
 * once, on every site, by the deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hr_failed_messages')) {
            return;
        }

        DB::table('hr_failed_messages')->whereNotNull('payload')->orderBy('id')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    $masked = HrPayloadMask::mask($row->payload);

                    if ($masked !== $row->payload) {
                        DB::table('hr_failed_messages')->where('id', $row->id)->update(['payload' => $masked]);
                    }
                }
            });
    }

    public function down(): void
    {
        // What was masked is not put back.
    }
};
