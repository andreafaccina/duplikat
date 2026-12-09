<?php

namespace App\Services\LoadTesting;

use App\Jobs\ProcessCopyExecution;
use App\Models\BillingPlan;
use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\EventIngestor;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class LoadTestRun
{
    public function __construct(private LoadTestGuard $guard, private EventIngestor $ingestor,
        private LoadWorkerProcessFactory $workers, private LoadSummary $summary) {}

    public function run(LoadProfile $profile): array
    {
        $database = $this->guard->assertEmpty();
        try {
            return $this->execute($profile, $database);
        } finally {
            $this->guard->release();
        }
    }

    private function execute(LoadProfile $profile, string $database): array
    {
        $runId = (string) Str::uuid();
        $started = $this->clock();
        $deadline = $started + $profile->timeout;
        $processes = [];
        $latencies = [];
        $starts = [];
        $terminal = [];
        $exitCodes = [];
        $replays = 0;
        $fatal = null;
        $ingestStart = null;
        $ingestEnd = null;
        $workerStart = null;
        $lastObserved = null;
        $workerEnd = null;
        $maxPollGap = 0.0;
        $queued = 0;
        $expected = $profile->users * $profile->events * $profile->followers;
        $this->guard->disableOutbound();
        try {
            if (Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]) !== 0) {
                throw new RuntimeException('load_migration_failed');
            }
            Schema::create('load_test_runs', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('state', 16);
                $table->json('profile');
                $table->timestamp('created_at');
            });
            DB::table('load_test_runs')->insert(['id' => $runId, 'state' => 'running', 'profile' => json_encode($profile->toArray(), JSON_THROW_ON_ERROR), 'created_at' => now()]);
            $fixtures = $this->fixtures($profile, $deadline);
            $ingestStart = $this->clock();
            for ($eventIndex = 0; $eventIndex < $profile->events; $eventIndex++) {
                foreach ($fixtures as $fixture) {
                    $this->checkDeadline($deadline);
                    $payload = ['event_id' => (string) Str::uuid(), 'master_account_id' => $fixture['master'],
                        'position_ref' => 'load-'.$eventIndex, 'kind' => 'open', 'symbol' => $eventIndex % 2 === 0 ? 'EURUSD' : 'GBPUSD', 'side' => 'buy', 'volume_micros' => 10000];
                    $eventStart = $this->clock();
                    [$event,$created] = $this->ingestor->ingest($fixture['user'], $payload);
                    if (! $created) {
                        throw new RuntimeException('load_unexpected_event_replay');
                    }
                    foreach (CopyExecution::where('trade_event_id', $event->id)->pluck('id') as $id) {
                        $starts[(int) $id] = $eventStart;
                    }
                    for ($replay = 0; $replay < $profile->replays; $replay++) {
                        if ($this->ingestor->ingest($fixture['user'], $payload)[1] !== false) {
                            throw new RuntimeException('load_event_deduplication_failed');
                        }
                        $replays++;
                    }
                }
            }
            foreach (array_keys($starts) as $executionId) {
                for ($duplicate = 0; $duplicate < $profile->duplicateJobs; $duplicate++) {
                    ProcessCopyExecution::dispatch($executionId)->onConnection('database')->onQueue('copy');
                }
            }
            $ingestEnd = $this->clock();
            $queued = DB::table('jobs')->where('queue', 'copy')->count();
            $workerStart = $this->clock();
            for ($worker = 0; $worker < min($profile->workers, max(1, $queued)); $worker++) {
                $this->checkDeadline($deadline);
                $processes[] = $this->workers->start($runId, $profile->timeout);
            }
            $pending = $starts;
            $previousPoll = $workerStart;
            do {
                $this->checkDeadline($deadline);
                $rows = $pending === [] ? collect() : CopyExecution::whereIn('id', array_keys($pending))->where('status', '!=', 'pending')->get(['id', 'status']);
                $observed = $this->clock();
                $maxPollGap = max($maxPollGap, $observed - $previousPoll);
                $previousPoll = $observed;
                foreach ($rows as $row) {
                    $terminal[$row->id] = $row->status;
                    $latencies[] = ($observed - $pending[$row->id]) * 1000;
                    unset($pending[$row->id]);
                    $lastObserved = $observed;
                }
                $running = 0;
                foreach ($processes as $index => $process) {
                    if (array_key_exists($index, $exitCodes)) {
                        continue;
                    }
                    if ($process->running()) {
                        $running++;
                    } else {
                        $exitCodes[$index] = $process->wait()->exitCode();
                    }
                }
                if ($running === 0) {
                    break;
                }
                Sleep::for($profile->pollMs)->milliseconds();
            } while (true);
            $workerEnd = $this->clock();
        } catch (Throwable $exception) {
            $fatal = in_array($exception->getMessage(), ['load_deadline_exceeded', 'load_migration_failed', 'load_event_deduplication_failed', 'load_unexpected_event_replay'], true)
                ? $exception->getMessage() : 'load_execution_failed';
        } finally {
            foreach ($processes as $index => $process) {
                try {
                    if ($process->running()) {
                        $this->workers->stop($process, $runId);
                    }
                    $exitCodes[$index] = $process->wait()->exitCode();
                } catch (Throwable) {
                    $fatal = 'load_worker_stop_failed';
                    $exitCodes[$index] = null;
                }
            }
        }
        $ended = $this->clock();
        if (! Schema::hasTable('load_test_runs') || ! Schema::hasTable('copy_executions')) {
            return ['run_id' => $runId, 'success' => false, 'fatal_code' => $fatal ?? 'load_setup_failed', 'profile' => $profile->toArray(),
                'backend' => ['driver' => 'mysql', 'database' => $database], 'runtime' => ['php' => PHP_VERSION, 'os' => PHP_OS_FAMILY],
                'total_seconds' => round($ended - $started, 6)];
        }
        if ($starts !== []) {
            $remaining = CopyExecution::whereIn('id', array_keys($starts))->whereNotIn('id', array_keys($terminal))->where('status', '!=', 'pending')->get(['id', 'status']);
            $observed = $this->clock();
            foreach ($remaining as $row) {
                $terminal[$row->id] = $row->status;
                $latencies[] = ($observed - $starts[$row->id]) * 1000;
                $lastObserved = $observed;
            }
        }
        $invariants = $this->invariants($profile, $expected, $queued, $replays);
        $simulated = CopyExecution::where('status', 'simulated')->count();
        $pendingCount = CopyExecution::where('status', 'pending')->count();
        $missing = max(0, $expected - CopyExecution::count());
        $errors = CopyExecution::whereNotIn('status', ['simulated', 'pending'])->count() + $pendingCount + $missing;
        $success = $fatal === null && ! in_array(false, $invariants, true) && $errors === 0 && count($latencies) === $expected
            && ! array_filter($exitCodes, fn (?int $exit): bool => $exit !== 0);
        DB::table('load_test_runs')->where('id', $runId)->update(['state' => $success ? 'complete' : 'failed']);
        $workerWindow = ($workerEnd ?? $ended) - ($workerStart ?? $ended);
        $endToEndWindow = ($lastObserved ?? $ended) - ($ingestStart ?? $ended);
        $version = (string) DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);
        preg_match('/[0-9]+\.[0-9]+\.[0-9]+/', $version, $versionMatch);

        return ['run_id' => $runId, 'success' => $success, 'generated_at' => now()->toISOString(), 'scope' => 'isolated CLI paper engine and database queue; no HTTP ingress, broker, VPS or production throughput measurement',
            'profile' => $profile->toArray(), 'backend' => ['driver' => DB::connection()->getDriverName(), 'database' => $database, 'version' => $versionMatch[0] ?? 'unknown'],
            'runtime' => ['php' => PHP_VERSION, 'laravel' => app()->version(), 'os' => PHP_OS_FAMILY, 'workers_launched' => count($processes), 'timer' => 'monotonic hrtime'],
            'windows_seconds' => ['setup' => round(($ingestStart ?? $ended) - $started, 6), 'ingestion_batch' => round(($ingestEnd ?? $ended) - ($ingestStart ?? $ended), 6),
                'worker_queue_drain' => round($workerWindow, 6), 'first_ingest_to_last_observed_completion' => round($endToEndWindow, 6), 'total' => round($ended - $started, 6)],
            'throughput' => ['unique_events_per_ingestion_second' => $this->summary->rate($profile->users * $profile->events, ($ingestEnd ?? $ended) - ($ingestStart ?? $ended)),
                'unique_executions_per_worker_window_second' => $this->summary->rate($simulated, $workerWindow),
                'unique_executions_per_end_to_end_second' => $this->summary->rate($simulated, $endToEndWindow)],
            'observed_latency' => $this->summary->latency($latencies), 'observation' => ['poll_interval_ms' => $profile->pollMs, 'max_observed_poll_gap_ms' => round($maxPollGap * 1000, 3),
                'semantics' => 'upper observed completion latency from immediately before event ingest; includes ingestion batching, child startup, queue wait and observer polling'],
            'counts' => ['expected_unique_events' => $profile->users * $profile->events, 'expected_unique_executions' => $expected, 'simulated' => $simulated,
                'queued_jobs_including_duplicates' => $queued, 'event_replays_confirmed' => $replays, 'remaining_jobs' => DB::table('jobs')->count(),
                'failed_jobs' => DB::table('failed_jobs')->count(), 'pending_executions' => $pendingCount, 'missing_executions' => $missing,
                'error_executions' => $errors, 'error_rate_fraction' => round($errors / $expected, 6)],
            'quota' => ['fixture_free_plan_overridden' => true, 'consumed' => DB::table('billing_usages')->where('status', 'consumed')->count(),
                'reserved' => DB::table('billing_usages')->where('status', 'reserved')->count()],
            'worker_exit_codes' => array_values($exitCodes), 'fatal_code' => $fatal, 'invariants' => $invariants];
    }

    private function fixtures(LoadProfile $profile, float $deadline): array
    {
        BillingPlan::where('code', 'free')->update(['max_copy_pairs' => $profile->followers, 'monthly_trade_limit' => null]);
        $password = Hash::make(Str::random(48));
        $fixtures = [];
        for ($index = 0; $index < $profile->users; $index++) {
            $this->checkDeadline($deadline);
            $user = User::create(['name' => 'Load fixture '.($index + 1), 'email' => 'load-'.($index + 1).'@invalid.example', 'password' => $password]);
            $master = TradingAccount::create(['user_id' => $user->id, 'name' => 'Load master', 'platform' => 'paper', 'mode' => 'paper', 'broker' => 'Isolated load',
                'login' => 'master-'.$index, 'max_order_micros' => 1000000, 'max_exposure_micros' => 1000000000]);
            for ($follower = 0; $follower < $profile->followers; $follower++) {
                $target = TradingAccount::create(['user_id' => $user->id, 'name' => 'Load follower', 'platform' => 'paper', 'mode' => 'paper', 'broker' => 'Isolated load',
                    'login' => 'follower-'.$index.'-'.$follower, 'max_order_micros' => 1000000, 'max_exposure_micros' => max(1000000, ($profile->events + 1) * 10000)]);
                CopyRule::create(['user_id' => $user->id, 'master_account_id' => $master->id, 'follower_account_id' => $target->id,
                    'multiplier_bps' => 10000, 'symbols' => ['EURUSD', 'GBPUSD'], 'enabled' => true]);
            }
            $fixtures[] = ['user' => $user->id, 'master' => $master->id];
        }

        return $fixtures;
    }

    private function invariants(LoadProfile $profile, int $expected, int $queued, int $replays): array
    {
        $tenantLeak = DB::table('copy_executions as x')->join('trade_events as e', 'e.id', '=', 'x.trade_event_id')->join('copy_rules as r', 'r.id', '=', 'x.copy_rule_id')
            ->where(fn ($query) => $query->whereColumn('x.user_id', '!=', 'e.user_id')->orWhereColumn('x.user_id', '!=', 'r.user_id')->orWhereColumn('e.master_account_id', '!=', 'r.master_account_id'))->exists();
        $positionLeak = DB::table('paper_positions as p')->join('copy_rules as r', 'r.id', '=', 'p.copy_rule_id')->join('trading_accounts as a', 'a.id', '=', 'p.follower_account_id')
            ->where(fn ($query) => $query->whereColumn('p.user_id', '!=', 'r.user_id')->orWhereColumn('p.user_id', '!=', 'a.user_id')->orWhereColumn('p.follower_account_id', '!=', 'r.follower_account_id'))->exists();
        $periods = DB::table('billing_usage_periods')->get(['user_id', 'consumed_count', 'reserved_count']);
        $quotaExact = $periods->count() === $profile->users && $periods->every(fn ($row): bool => (int) $row->consumed_count === $profile->events * $profile->followers && (int) $row->reserved_count === 0);

        return ['event_deduplication' => DB::table('trade_events')->count() === $profile->users * $profile->events && $replays === $profile->users * $profile->events * $profile->replays,
            'execution_fanout_exact' => DB::table('copy_executions')->count() === $expected, 'database_jobs_exact' => $queued === $expected * (1 + $profile->duplicateJobs),
            'paper_positions_exact' => DB::table('paper_positions')->count() === $expected && ! DB::table('paper_positions')->where('volume_micros', '!=', 10000)->exists(),
            'tenant_isolation' => ! $tenantLeak && ! $positionLeak, 'quota_per_user_exact' => $quotaExact,
            'quota_consumed_once' => DB::table('billing_usages')->where('status', 'consumed')->count() === $expected && ! DB::table('billing_usages')->where('status', 'reserved')->exists(),
            'queue_drained' => ! DB::table('jobs')->exists() && ! DB::table('failed_jobs')->exists(),
            'no_broker_records' => ! DB::table('ctrader_connections')->exists() && ! DB::table('terminal_links')->exists(),
            'no_payment_records' => ! DB::table('billing_checkouts')->exists() && ! DB::table('billing_subscriptions')->exists()];
    }

    private function checkDeadline(float $deadline): void
    {
        if ($this->clock() >= $deadline) {
            throw new RuntimeException('load_deadline_exceeded');
        }
    }

    protected function clock(): float
    {
        return hrtime(true) / 1_000_000_000;
    }
}
