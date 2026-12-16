<?php

namespace Tests\Feature;

use App\Support\HrPayloadMask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Broken HR messages are kept without TC numbers, older ones included.
 */
class HrPayloadMaskTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_eleven_digit_number_is_masked_and_nothing_else(): void
    {
        $payload = '{"data":{"tcKimlikNo":"12345678901","identity":12345678901,"personnelId":"a1b2","sicil":"1234567890","uzun":"123456789012"}}';

        $masked = HrPayloadMask::mask($payload);

        $this->assertStringNotContainsString('12345678901"', $masked);
        $this->assertStringNotContainsString(':12345678901', $masked);
        $this->assertStringContainsString('"tcKimlikNo":"'.HrPayloadMask::MASK.'"', $masked);
        $this->assertStringContainsString('"sicil":"1234567890"', $masked, 'ten digits stay');
        $this->assertStringContainsString('"uzun":"123456789012"', $masked, 'twelve digits stay');
        $this->assertNull(HrPayloadMask::mask(null));
    }

    public function test_older_broken_messages_are_masked_by_the_migration(): void
    {
        $id = DB::table('hr_failed_messages')->insertGetId([
            'topic' => 't', 'partition' => 0, 'offset' => 1, 'payload' => 'bozuk {"tc":"12345678901"',
            'error' => 'Mesaj geçerli JSON değil.', 'created_at' => now(), 'updated_at' => now(),
        ]);

        (require database_path('migrations/2026_12_16_230000_mask_tc_in_hr_failed_messages.php'))->up();

        $this->assertSame('bozuk {"tc":"'.HrPayloadMask::MASK.'"', DB::table('hr_failed_messages')->where('id', $id)->value('payload'));
    }
}
