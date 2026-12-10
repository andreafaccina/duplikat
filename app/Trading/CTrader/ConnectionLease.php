<?php

namespace App\Trading\CTrader;

use App\Models\CTraderConnection;
use App\Trading\TradingEnvironment;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ConnectionLease
{
    public function acquire(int $connectionId, string $owner): bool
    {
        return DB::transaction(function () use ($connectionId, $owner): bool {
            $connection = CTraderConnection::whereKey($connectionId)->lockForUpdate()->firstOrFail();
            if ($connection->status === 'revoked' || ! $connection->access_token || ! app(TradingEnvironment::class)->enabled($connection->environment ?? 'demo')) {
                return false;
            }
            if ($connection->lease_owner && $connection->lease_owner !== $owner && $connection->lease_expires_at?->isFuture()) {
                return false;
            }
            $connection->update(['lease_owner' => $owner, 'lease_expires_at' => now()->addSeconds($this->lifetime())]);

            return true;
        }, 3);
    }

    /**
     * MySQL can report no changed rows for a same-second renewal. A locking
     * primary read distinguishes that no-op from a lease that is no longer ours.
     */
    public function renew(int $connectionId, string $owner): void
    {
        $lease = CTraderConnection::whereKey($connectionId)->where('lease_owner', $owner)
            ->where('lease_expires_at', '>', now())->where('status', '!=', 'revoked')
            ->whereIn('environment', app(TradingEnvironment::class)->enabled('live') ? ['demo', 'live'] : ['demo']);
        $count = (clone $lease)->update(['lease_expires_at' => now()->addSeconds($this->lifetime()), 'last_heartbeat_at' => now()]);
        if ($count !== 1 && ! (clone $lease)->where('lease_expires_at', '>', now())->lockForUpdate()->exists()) {
            throw new RuntimeException('ctrader_worker_lease_lost');
        }
    }

    public function release(int $connectionId, string $owner): void
    {
        CTraderConnection::whereKey($connectionId)->where('lease_owner', $owner)
            ->update(['lease_owner' => null, 'lease_expires_at' => null]);
    }

    private function lifetime(): int
    {
        return max(60, 3 * (int) config('ctrader.request_timeout_seconds', 10), (int) config('ctrader.lease_seconds', 120));
    }
}
