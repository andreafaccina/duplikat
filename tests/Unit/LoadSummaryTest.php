<?php

namespace Tests\Unit;

use App\Services\LoadTesting\LoadProfile;
use App\Services\LoadTesting\LoadSummary;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class LoadSummaryTest extends TestCase
{
    public function test_observed_percentiles_use_nearest_rank_without_inventing_missing_samples(): void
    {
        $summary = new LoadSummary;
        $this->assertSame(['sample_count' => 5, 'p50_ms' => 30.0, 'p95_ms' => 100.0, 'p99_ms' => 100.0, 'max_ms' => 100.0], $summary->latency([100, 10, 40, 20, 30]));
        $this->assertSame(['sample_count' => 0, 'p50_ms' => null, 'p95_ms' => null, 'p99_ms' => null, 'max_ms' => null], $summary->latency([]));
        $this->assertSame(25.0, $summary->rate(100, 4));
        $this->assertNull($summary->rate(100, 0));
    }

    public function test_profiles_cannot_exceed_the_total_queue_job_or_runtime_bounds(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new LoadProfile(users: 20, followers: 10, events: 200, workers: 8, timeout: 60);
    }
}
