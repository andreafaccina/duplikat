<?php

namespace App\Trading\CTrader;

use App\Models\CTraderConnection;
use App\Trading\TradingEnvironment;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;
use Throwable;

class CTraderSupervisor
{
    /** @var array<int,array{process:InvokedProcess,started:float,stop_at:?float}> */
    private array $children = [];

    /** @var array<int,array{failures:int,retry_at:float,last_exit:float}> */
    private array $backoffs = [];

    private int $cursor = 0;

    private int $restarts = 0;

    private bool $stopping = false;

    public function __construct(private WorkerProcessFactory $processes) {}

    /**
     * Discovery reads identifiers only. Each child independently acquires the existing fenced connection lease.
     *
     * @return array{active:int,capacity:int,shard_index:int,shard_count:int,backoff:int,restarts:int}
     */
    public function tick(SupervisorOptions $options, ?float $time = null): array
    {
        $time ??= hrtime(true) / 1_000_000_000;
        if ($this->stopping) {
            $this->drain($time);

            return $this->statistics($options, $time);
        }
        $this->collectExited($time, $options);
        if ($this->children !== []) {
            $authorized = $this->authorized()->whereIn('id', array_keys($this->children))->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
            foreach ($this->children as $id => $child) {
                if (! in_array($id, $authorized, true) && $child['stop_at'] === null) {
                    $this->children[$id]['stop_at'] = $time + $options->stopGraceSeconds;
                    $this->processes->requestStop($child['process']);
                }
            }
        }
        $this->collectExited($time, $options);
        if (count($this->children) < $options->concurrency) {
            $query = $this->authorized()->whereRaw('id % ? = ?', [$options->shardCount, $options->shardIndex])
                ->where(fn (Builder $lease): Builder => $lease->whereNull('lease_owner')->orWhereNull('lease_expires_at')->orWhere('lease_expires_at', '<=', now()))
                ->whereNotIn('id', array_keys($this->children));
            $ids = (clone $query)->where('id', '>', $this->cursor)->orderBy('id')->limit($options->discoveryLimit)->pluck('id');
            if ($ids->isEmpty() && $this->cursor > 0) {
                $this->cursor = 0;
                $ids = $query->orderBy('id')->limit($options->discoveryLimit)->pluck('id');
            }
            foreach ($ids as $rawId) {
                $id = (int) $rawId;
                $this->cursor = $id;
                if (($this->backoffs[$id]['retry_at'] ?? 0) > $time) {
                    continue;
                }
                try {
                    $process = $this->processes->start($id);
                    $this->children[$id] = ['process' => $process, 'started' => $time, 'stop_at' => null];
                } catch (Throwable) {
                    $this->failed($id, $time, $options);
                }
                if (count($this->children) >= $options->concurrency) {
                    break;
                }
            }
        }
        foreach ($this->backoffs as $id => $backoff) {
            if (! isset($this->children[$id]) && $time - $backoff['last_exit'] > max(60, $options->restartMaxBackoffSeconds * 2)) {
                unset($this->backoffs[$id]);
            }
        }
        while (count($this->backoffs) > 2048) {
            unset($this->backoffs[array_key_first($this->backoffs)]);
        }

        return $this->statistics($options, $time);
    }

    public function requestShutdown(float $graceSeconds, ?float $time = null): void
    {
        if ($this->stopping) {
            return;
        }
        $this->stopping = true;
        $time ??= hrtime(true) / 1_000_000_000;
        foreach ($this->children as $id => $child) {
            $this->children[$id]['stop_at'] = $time + max(0, $graceSeconds);
            try {
                $this->processes->requestStop($child['process']);
            } catch (Throwable) {
                // Every child still receives the common forced-stop deadline.
            }
        }
    }

    /** A common deadline bounds the shutdown of all children, rather than waiting one grace period per child. */
    public function drain(?float $time = null): bool
    {
        $this->collectExited($time ?? hrtime(true) / 1_000_000_000, null);

        return $this->children === [];
    }

    public function forceShutdown(): void
    {
        $this->stopping = true;
        $failed = false;
        foreach ($this->children as $id => $child) {
            try {
                $this->processes->forceStop($child['process']);
                unset($this->children[$id]);
            } catch (Throwable) {
                $failed = true;
            }
        }
        if ($failed) {
            throw new RuntimeException('ctrader_supervisor_stop_failed');
        }
    }

    /** @return array{active:int,capacity:int,shard_index:int,shard_count:int,backoff:int,restarts:int} */
    public function statistics(SupervisorOptions $options, ?float $time = null): array
    {
        $time ??= hrtime(true) / 1_000_000_000;

        return ['active' => count($this->children), 'capacity' => $options->concurrency, 'shard_index' => $options->shardIndex,
            'shard_count' => $options->shardCount, 'backoff' => count(array_filter($this->backoffs, fn (array $state): bool => $state['retry_at'] > $time)),
            'restarts' => $this->restarts];
    }

    private function authorized(): Builder
    {
        return CTraderConnection::query()->where('status', '!=', 'revoked')->whereNotNull('access_token')
            ->where(fn (Builder $query) => $query->whereNull('maintenance_state')->orWhereNotIn('maintenance_state', ['requested', 'running']))
            ->whereIn('environment', app(TradingEnvironment::class)->enabled('live') ? ['demo', 'live'] : ['demo']);
    }

    private function collectExited(float $time, ?SupervisorOptions $options): void
    {
        foreach ($this->children as $id => $child) {
            if ($child['stop_at'] !== null && $time >= $child['stop_at'] && $child['process']->running()) {
                $this->processes->forceStop($child['process']);
            }
            if ($child['process']->running()) {
                continue;
            }
            $child['process']->wait();
            unset($this->children[$id]);
            if ($child['stop_at'] === null && $options !== null) {
                if ($time - $child['started'] >= $options->stableSeconds) {
                    unset($this->backoffs[$id]);
                }
                $this->failed($id, $time, $options);
            }
        }
    }

    private function failed(int $id, float $time, SupervisorOptions $options): void
    {
        $failures = min(16, ($this->backoffs[$id]['failures'] ?? 0) + 1);
        $base = min($options->restartMaxBackoffSeconds, $options->restartBackoffSeconds * (2 ** ($failures - 1)));
        $jitter = ((int) sprintf('%u', crc32($id.':'.$failures)) % 1000) / 1000 * min(1, $base / 4);
        $this->backoffs[$id] = ['failures' => $failures, 'retry_at' => $time + min($options->restartMaxBackoffSeconds, $base + $jitter), 'last_exit' => $time];
        $this->restarts++;
    }
}
