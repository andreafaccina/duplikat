<?php

namespace App\Trading\CTrader;

use App\Models\CTraderConnection;
use App\Models\User;
use App\Services\CTraderOAuth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ConnectionMaintenance
{
    public function request(CTraderConnection $connection): array
    {
        return DB::transaction(function () use ($connection): array {
            User::whereKey($connection->user_id)->lockForUpdate()->firstOrFail();
            $current = CTraderConnection::where('user_id', $connection->user_id)->whereKey($connection->id)->lockForUpdate()->firstOrFail();
            abort_if($current->status === 'revoked', 409, 'Ricollegare cTrader prima della manutenzione.');
            if (! in_array($current->maintenance_state, ['requested', 'running'], true)) {
                $current->forceFill(['maintenance_state' => 'requested', 'maintenance_id' => (string) Str::uuid(),
                    'maintenance_requested_at' => now(), 'maintenance_completed_at' => null, 'maintenance_error' => null])->save();
            }

            return ['state' => $current->maintenance_state, 'requested_at' => $current->maintenance_requested_at, 'connection_id' => $current->id];
        }, 3);
    }

    /** A separate scheduler process performs I/O after the copier has drained and released its own lease. */
    public function runOne(CTraderOAuth $oauth): bool
    {
        $candidate = CTraderConnection::whereIn('maintenance_state', ['requested', 'running'])->where('status', '!=', 'revoked')
            ->where(fn ($query) => $query->whereNull('lease_owner')->orWhereNull('lease_expires_at')->orWhere('lease_expires_at', '<=', now()))
            ->orderBy('maintenance_requested_at')->first();
        if (! $candidate) {
            return false;
        }
        $lock = Cache::lock('ctrader:maintenance:'.$candidate->id, 1800);
        if (! $lock->get()) {
            return false;
        }
        try {
            $claimed = DB::transaction(function () use ($candidate): ?CTraderConnection {
                User::whereKey($candidate->user_id)->lockForUpdate()->firstOrFail();
                $current = CTraderConnection::whereKey($candidate->id)->lockForUpdate()->firstOrFail();
                if (! in_array($current->maintenance_state, ['requested', 'running'], true) || $current->lease_owner && $current->lease_expires_at?->isFuture()) {
                    return null;
                }
                $current->forceFill(['maintenance_state' => 'running'])->save();

                return $current;
            }, 3);
            if (! $claimed) {
                return false;
            }
            try {
                $oauth->synchronize($claimed);
                $state = 'completed';
                $error = null;
            } catch (Throwable) {
                $state = 'failed';
                $error = 'metadata_refresh_failed';
            }
            CTraderConnection::whereKey($claimed->id)->where('maintenance_id', $claimed->maintenance_id)->where('maintenance_state', 'running')
                ->update(['maintenance_state' => $state, 'maintenance_error' => $error, 'maintenance_completed_at' => now()]);

            return true;
        } finally {
            $lock->release();
        }
    }
}
