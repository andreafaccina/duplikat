<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class RuntimeHeartbeat
{
    public const COMPONENTS = ['ctrader_supervisor', 'queue_worker', 'scheduler', 'gateway'];

    /** @param array{active?:int,capacity?:int,shard_index?:int,shard_count?:int,backoff?:int,restarts?:int,queue?:string,processed?:int,failed?:int} $details */
    public function record(string $component, string $instance, string $status, int $ttlSeconds = 45, array $details = []): void
    {
        if (! in_array($component, self::COMPONENTS, true) || preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D', $instance) !== 1
            || ! in_array($status, ['running', 'stopping', 'stopped', 'error'], true) || $ttlSeconds < 1 || $ttlSeconds > 3600
            || array_diff(array_keys($details), ['active', 'capacity', 'shard_index', 'shard_count', 'backoff', 'restarts', 'queue', 'processed', 'failed']) !== []) {
            throw new InvalidArgumentException('Invalid runtime heartbeat metadata.');
        }
        foreach ($details as $key => $value) {
            if ($key === 'queue') {
                if (! is_string($value) || preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $value) !== 1) {
                    throw new InvalidArgumentException('Invalid runtime heartbeat queue.');
                }
            } elseif (! is_int($value) || $value < 0) {
                throw new InvalidArgumentException('Runtime heartbeat counters must be non-negative integers.');
            }
        }
        $now = now();
        DB::table('runtime_heartbeats')->upsert([['component' => $component, 'instance' => $instance, 'status' => $status,
            'last_seen_at' => $now, 'expires_at' => in_array($status, ['stopped', 'error'], true) ? $now : $now->copy()->addSeconds($ttlSeconds),
            'details' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR)]], ['component', 'instance'],
            ['status', 'last_seen_at', 'expires_at', 'details']);
    }

    public function forgetExpired(int $retentionSeconds = 86400, int $limit = 500): int
    {
        if ($retentionSeconds < 0 || $retentionSeconds > 31536000 || $limit < 1 || $limit > 5000) {
            throw new InvalidArgumentException('Invalid heartbeat retention bounds.');
        }
        $cutoff = now()->subSeconds($retentionSeconds);
        $ids = DB::table('runtime_heartbeats')->where('expires_at', '<', $cutoff)->orderBy('expires_at')->orderBy('id')->limit($limit)->pluck('id');

        return $ids->isEmpty() ? 0 : DB::table('runtime_heartbeats')->whereIn('id', $ids)->where('expires_at','<',$cutoff)->delete();
    }
}
