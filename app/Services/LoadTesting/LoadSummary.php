<?php

namespace App\Services\LoadTesting;

class LoadSummary
{
    public function latency(array $milliseconds): array
    {
        sort($milliseconds, SORT_NUMERIC);
        $count = count($milliseconds);
        $percentile = fn (float $p): ?float => $count === 0 ? null : round($milliseconds[max(0, (int) ceil($count * $p) - 1)], 3);

        return ['sample_count' => $count, 'p50_ms' => $percentile(0.5), 'p95_ms' => $percentile(0.95), 'p99_ms' => $percentile(0.99),
            'max_ms' => $count === 0 ? null : round($milliseconds[$count - 1], 3)];
    }

    public function rate(int $count, float $seconds): ?float
    {
        return $seconds > 0 ? round($count / $seconds, 3) : null;
    }
}
