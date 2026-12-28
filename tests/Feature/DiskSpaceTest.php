<?php

namespace Tests\Feature;

use App\Services\SystemHealth;
use App\Support\DiskSpace;
use Tests\TestCase;

/**
 * A full disk stopped MySQL on 17.12.2026: the administrators hear past
 * 90 % (told by SystemHealth, SystemHealthTest).
 */
class DiskSpaceTest extends TestCase
{
    public function test_usage_is_read_from_the_disk_the_site_runs_on(): void
    {
        $usage = DiskSpace::usage();

        $this->assertGreaterThan(0, $usage['total_gb']);
        $this->assertGreaterThanOrEqual(0, $usage['percent']);
        $this->assertLessThanOrEqual(100, $usage['percent']);
    }

    public function test_past_the_alert_line_it_counts_as_a_problem(): void
    {
        $this->assertFalse(SystemHealth::diskStatus(['percent' => 89, 'free_gb' => 22.0, 'total_gb' => 200.0])['broken']);

        $status = SystemHealth::diskStatus(['percent' => 90, 'free_gb' => 20.0, 'total_gb' => 200.0]);
        $this->assertTrue($status['broken']);
        $this->assertStringContainsString('%90 dolu (20 GB boş', $status['reason']);
        $this->assertStringContainsString('docker image prune', $status['advice']);
    }
}
