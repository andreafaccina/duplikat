<?php

namespace App\Services;

use App\Models\CopyRule;
use App\Models\CTraderConnection;
use App\Models\TerminalLink;
use App\Services\Billing\QuotaAlerts;
use App\Services\Billing\RenewalAlerts;
use App\Trading\TradingEnvironment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class MonitoringSnapshot
{
    private const int HeartbeatStaleSeconds = 30;

    private const int PendingStaleSeconds = 60;

    private const int LatencyWindowHours = 24;

    private const int LatencySampleLimit = 500;

    public function __construct(private QuotaAlerts $quotaAlerts, private RenewalAlerts $renewalAlerts) {}

    /** @return array<string, mixed> */
    public function forUser(int $userId): array
    {
        $now = CarbonImmutable::now();
        $billing = $this->quotaAlerts->forUser($userId, $now);
        $renewal = $this->renewalAlerts->forUser($userId, $now);
        $connections = $this->connections($userId, $now);
        $issues = [];
        foreach ($connections as $connection) {
            foreach ($connection['issues'] as $code) {
                $issues[] = $this->issue($code, $connection['kind'] === 'ctrader' ? 'ctrader' : 'terminals', 1, (int) explode(':', $connection['key'])[1]);
            }
        }

        $terminalUncertain = $this->commands('terminal_commands', $userId)->where('status', 'unknown')->count()
            + $this->commands('terminal_netting_commands', $userId)->where('status', 'unknown')->count();
        $ctraderUncertain = $this->commands('ctrader_commands', $userId)->where('status', 'unknown')->count()
            + DB::table('ctrader_pending_orders as pending')->join('ctrader_commands as command', 'command.id', '=', 'pending.place_command_id')
                ->where('pending.user_id', $userId)->where('command.user_id', $userId)->where('pending.status', 'needs_review')->where('command.status', '!=', 'unknown')->count();
        $cutoff = $now->subSeconds(self::PendingStaleSeconds);
        $terminalStale = $this->commands('terminal_commands', $userId)->whereIn('status', ['queued', 'dispatched', 'retry_requested'])->where('created_at', '<', $cutoff)->count()
            + $this->commands('terminal_netting_commands', $userId)->whereIn('status', ['queued', 'dispatched'])->where('created_at', '<', $cutoff)->count();
        $nettingQuarantined = $this->commands('terminal_netting_ledgers', $userId)->where('status', 'quarantined')->count();
        $ctraderStale = $this->commands('ctrader_commands', $userId)->whereIn('status', ['prepared', 'submitting', 'submitted', 'accepted', 'partially_filled', 'retry_requested'])
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('ctrader_pending_orders as pending')
                ->whereColumn('pending.place_command_id', 'ctrader_commands.id')->where('pending.user_id', $userId)
                ->where('pending.status', 'unresolved')->where('ctrader_commands.status', 'accepted'))
            ->where('created_at', '<', $cutoff)->count();
        $paperStale = $this->commands('copy_executions', $userId)->where('status', 'pending')->where('created_at', '<', $cutoff)->count();
        $paperFailed = $this->commands('copy_executions', $userId)->where('status', 'failed')->count();
        foreach ([
            ['terminal_uncertain_commands', 'terminals', $terminalUncertain],
            ['ctrader_uncertain_commands', 'ctrader', $ctraderUncertain],
            ['terminal_pending_stale', 'terminals', $terminalStale],
            ['terminal_netting_quarantined', 'terminals', $nettingQuarantined],
            ['ctrader_pending_stale', 'ctrader', $ctraderStale],
            ['paper_pending_stale', 'activity', $paperStale],
            ['paper_failed', 'activity', $paperFailed],
        ] as [$code, $source, $count]) {
            if ($count > 0) {
                $issues[] = $this->issue($code, $source, $count);
            }
        }
        if ($billing['issue'] !== null) {
            $issues[] = $billing['issue'];
        }
        if ($renewal['issue'] !== null) {
            $issues[] = $renewal['issue'];
        }

        $attention = count(array_filter($connections, static fn (array $connection): bool => $connection['issues'] !== []));
        $online = count(array_filter($connections, static fn (array $connection): bool => $connection['status'] === 'online'));
        $active = count(array_filter($connections, static fn (array $connection): bool => $connection['status'] !== 'revoked'));

        return [
            'generated_at' => $now->toIso8601String(),
            'thresholds' => [
                'heartbeat_stale_seconds' => self::HeartbeatStaleSeconds,
                'pending_stale_seconds' => self::PendingStaleSeconds,
                'latency_window_hours' => self::LatencyWindowHours,
                'latency_sample_limit' => self::LatencySampleLimit,
            ],
            'summary' => [
                'status' => $issues !== [] ? 'attention' : ($active === 0 ? 'idle' : 'healthy'),
                'connections_total' => count($connections),
                'connections_online' => $online,
                'connections_attention' => $attention,
                'issues_total' => array_sum(array_column($issues, 'count')),
                'uncertain_commands' => $terminalUncertain + $ctraderUncertain,
                'paper_failed' => $paperFailed,
                'pending_stale' => $terminalStale + $ctraderStale + $paperStale,
            ],
            'connections' => $connections,
            'issues' => $issues,
            'billing_quota' => $billing['quota'],
            'billing_renewal' => $renewal['renewal'],
            'latency' => $this->latency('terminal_commands', $userId, $now),
            'ctrader_latency' => $this->latency('ctrader_commands', $userId, $now),
        ];
    }

    /** @return list<array{key: string, kind: string, name: string, status: string, last_seen_at: ?string, issues: list<string>}> */
    private function connections(int $userId, CarbonImmutable $now): array
    {
        $connections = [];
        $links = TerminalLink::where('user_id', $userId)->with([
            'account' => fn ($query) => $query->where('user_id', $userId)->select('id', 'name', 'account_type', 'mode'),
            'snapshot:id,terminal_link_id,account_state,continuity_ok',
        ])->orderBy('id')->limit(100)->get(['id', 'trading_account_id', 'platform', 'status', 'last_seen_at', 'lease_expires_at']);
        $masters = CopyRule::where('user_id', $userId)->whereIn('master_account_id', $links->pluck('trading_account_id'))->pluck('master_account_id')->all();
        $followers = CopyRule::where('user_id', $userId)->whereIn('follower_account_id', $links->pluck('trading_account_id'))->pluck('follower_account_id')->all();
        foreach ($links as $link) {
            $status = $this->connectionStatus($link->status, $link->last_seen_at, $link->lease_expires_at, $now);
            $codes = $this->connectionIssues($status);
            if ($status !== 'revoked' && $link->account?->mode === 'terminal_live' && ! app(TradingEnvironment::class)->enabled('live')) {
                $codes[] = 'trading_live_disabled';
            }
            if ($status !== 'revoked') {
                if ($link->snapshot?->continuity_ok === false) {
                    $codes[] = 'terminal_continuity_lost';
                }
                $readOnlyMaster = $link->account?->account_type === 'NETTED' && in_array($link->trading_account_id, $masters, true) && ! in_array($link->trading_account_id, $followers, true);
                if (($link->snapshot?->account_state['trade_allowed'] ?? null) === false && ! $readOnlyMaster) {
                    $codes[] = 'terminal_trading_disabled';
                }
                if (($link->snapshot?->account_state['connected'] ?? null) === false) {
                    $codes[] = 'terminal_broker_disconnected';
                }
                if ($status === 'online' && ! $link->snapshot) {
                    $codes[] = 'terminal_snapshot_missing';
                }
            }
            $connections[] = [
                'key' => 'terminal:'.$link->id,
                'kind' => $link->platform,
                'name' => $link->account?->name ?? 'Terminale #'.$link->id,
                'status' => $status,
                'last_seen_at' => $link->last_seen_at?->toIso8601String(),
                'issues' => $codes,
            ];
        }
        foreach (CTraderConnection::where('user_id', $userId)->orderBy('id')->limit(100)->get(['id', 'status', 'environment', 'last_heartbeat_at', 'lease_expires_at']) as $connection) {
            $status = $this->connectionStatus($connection->status, $connection->last_heartbeat_at, $connection->lease_expires_at, $now);
            $codes = $this->connectionIssues($status);
            if ($status !== 'revoked' && $connection->environment === 'live' && ! app(TradingEnvironment::class)->enabled('live')) {
                $codes[] = 'trading_live_disabled';
            }
            $connections[] = [
                'key' => 'ctrader:'.$connection->id,
                'kind' => 'ctrader',
                'name' => 'Connessione cTrader '.($connection->environment === 'live' ? 'live' : 'demo'),
                'status' => $status,
                'last_seen_at' => $connection->last_heartbeat_at?->toIso8601String(),
                'issues' => $codes,
            ];
        }

        return $connections;
    }

    private function connectionStatus(string $status, ?CarbonImmutable $lastSeen, ?CarbonImmutable $leaseExpires, CarbonImmutable $now): string
    {
        if ($status === 'revoked') {
            return 'revoked';
        }
        if ($status === 'error') {
            return 'error';
        }
        if ($status === 'waiting' || ($status === 'disconnected' && $lastSeen === null)) {
            return 'waiting';
        }
        if (in_array($status, ['online', 'connected'], true) && $lastSeen !== null && $lastSeen->betweenIncluded($now->subSeconds(self::HeartbeatStaleSeconds), $now) && $leaseExpires?->greaterThan($now)) {
            return 'online';
        }

        return 'offline';
    }

    /** @return list<string> */
    private function connectionIssues(string $status): array
    {
        return in_array($status, ['waiting', 'offline', 'error'], true) ? ['connection_'.$status] : [];
    }

    /** @return array{key: string, severity: string, code: string, source: string, entity_id: ?int, count: int} */
    private function issue(string $code, string $source, int $count, ?int $entityId = null): array
    {
        return [
            'key' => $source.':'.($entityId ?? 'all').':'.$code,
            'severity' => in_array($code, ['terminal_uncertain_commands', 'ctrader_uncertain_commands', 'paper_failed'], true) ? 'critical' : 'warning',
            'code' => $code,
            'source' => $source,
            'entity_id' => $entityId,
            'count' => $count,
        ];
    }

    private function commands(string $table, int $userId): Builder
    {
        return DB::table($table)->where('user_id', $userId);
    }

    /** @return array<string, mixed> */
    private function latency(string $table, int $userId, CarbonImmutable $now): array
    {
        $samples = $this->commands($table, $userId)
            ->when($table === 'ctrader_commands', fn (Builder $query): Builder => $query->where('status', 'filled'))
            ->when($table === 'ctrader_commands', fn (Builder $query): Builder => $query->whereNotExists(fn (Builder $pending) => $pending->selectRaw('1')
                ->from('ctrader_pending_orders')->whereColumn('ctrader_pending_orders.place_command_id', 'ctrader_commands.id')))
            ->whereBetween('confirmed_at_ms', [$now->subHours(self::LatencyWindowHours)->getTimestampMs(), $now->getTimestampMs()])
            ->whereNotNull('queued_at_ms')->whereNotNull('dispatched_at_ms')->where('queued_at_ms', '>=', 0)
            ->whereColumn('dispatched_at_ms', '>=', 'queued_at_ms')->whereColumn('confirmed_at_ms', '>=', 'dispatched_at_ms')
            ->orderByDesc('confirmed_at_ms')->orderByDesc('id')->limit(self::LatencySampleLimit)
            ->get(['queued_at_ms', 'dispatched_at_ms', 'confirmed_at_ms']);
        $queue = [];
        $confirmation = [];
        $total = [];
        foreach ($samples as $sample) {
            $queue[] = (int) $sample->dispatched_at_ms - (int) $sample->queued_at_ms;
            $confirmation[] = (int) $sample->confirmed_at_ms - (int) $sample->dispatched_at_ms;
            $total[] = (int) $sample->confirmed_at_ms - (int) $sample->queued_at_ms;
        }

        return [
            'source' => $table,
            'window_hours' => self::LatencyWindowHours,
            'sample_limit' => self::LatencySampleLimit,
            'samples' => $samples->count(),
            'queue_wait' => $this->percentiles($queue),
            'confirmation' => $this->percentiles($confirmation),
            'total' => $this->percentiles($total),
        ];
    }

    /**
     * @param  list<int>  $samples
     * @return array{samples: int, p50_ms: ?int, p95_ms: ?int, max_ms: ?int}
     */
    private function percentiles(array $samples): array
    {
        sort($samples, SORT_NUMERIC);
        $count = count($samples);

        return [
            'samples' => $count,
            'p50_ms' => $count === 0 ? null : $samples[(int) ceil($count * 0.5) - 1],
            'p95_ms' => $count === 0 ? null : $samples[(int) ceil($count * 0.95) - 1],
            'max_ms' => $count === 0 ? null : $samples[$count - 1],
        ];
    }
}
