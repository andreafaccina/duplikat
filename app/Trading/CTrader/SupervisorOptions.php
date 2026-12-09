<?php

namespace App\Trading\CTrader;

use InvalidArgumentException;

class SupervisorOptions
{
    public function __construct(public readonly int $concurrency = 8, public readonly int $shardCount = 1, public readonly int $shardIndex = 0,
        public readonly float $pollSeconds = 1, public readonly int $discoveryLimit = 100, public readonly float $restartBackoffSeconds = 2,
        public readonly float $restartMaxBackoffSeconds = 60, public readonly float $stopGraceSeconds = 20, public readonly float $stableSeconds = 60)
    {
        if ($concurrency < 1 || $concurrency > 256 || $shardCount < 1 || $shardCount > 65536 || $shardIndex < 0 || $shardIndex >= $shardCount
            || ! is_finite($pollSeconds) || $pollSeconds < 0.1 || $pollSeconds > 30 || $discoveryLimit < 1 || $discoveryLimit > 1000
            || ! is_finite($restartBackoffSeconds) || $restartBackoffSeconds < 0.1 || $restartBackoffSeconds > 60
            || ! is_finite($restartMaxBackoffSeconds) || $restartMaxBackoffSeconds < $restartBackoffSeconds || $restartMaxBackoffSeconds > 3600
            || ! is_finite($stopGraceSeconds) || $stopGraceSeconds < 0 || $stopGraceSeconds > 120
            || ! is_finite($stableSeconds) || $stableSeconds < 1 || $stableSeconds > 3600) {
            throw new InvalidArgumentException('Invalid cTrader supervisor limits or shard configuration.');
        }
    }

    public static function configured(?int $concurrency = null, ?int $shardCount = null, ?int $shardIndex = null): self
    {
        return new self($concurrency ?? (int) config('ctrader.supervisor.concurrency', 8), $shardCount ?? (int) config('ctrader.supervisor.shard_count', 1),
            $shardIndex ?? (int) config('ctrader.supervisor.shard_index', 0), (float) config('ctrader.supervisor.poll_seconds', 1),
            (int) config('ctrader.supervisor.discovery_limit', 100), (float) config('ctrader.supervisor.restart_backoff_seconds', 2),
            (float) config('ctrader.supervisor.restart_max_backoff_seconds', 60), (float) config('ctrader.supervisor.stop_grace_seconds', 20),
            (float) config('ctrader.supervisor.stable_seconds',60));
    }
}
