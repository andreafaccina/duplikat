<?php

namespace App\Jobs;

use App\Models\AuditEntry;
use App\Models\CopyExecution;
use App\Models\TradingAccount;
use App\Models\User;
use App\Trading\PaperAdapter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessCopyExecution implements ShouldQueue
{
    use Queueable;

    public int $tries = 30;

    public int $timeout = 20;

    public int $generation = 1;

    public function __construct(public int $executionId, int $generation = 1)
    {
        $this->generation = $generation;
    }

    public function backoff(): array
    {
        return [2, 5, 10, 30];
    }

    public function handle(PaperAdapter $adapter): void
    {
        // Resolve routing before the transaction. Under MySQL REPEATABLE READ a
        // regular read before the owner lock would freeze a stale risk snapshot.
        $initial = CopyExecution::findOrFail($this->executionId);
        $done = DB::transaction(function () use ($adapter, $initial) {
            $owner = User::whereKey($initial->user_id)->lockForUpdate()->firstOrFail();
            $execution = CopyExecution::with(['event', 'rule'])->findOrFail($this->executionId);
            if ($execution->status !== 'pending' || $execution->dispatch_generation !== $this->generation) {
                return true;
            }
            $follower = TradingAccount::findOrFail($execution->rule->follower_account_id);

            return $adapter->execute($execution, $execution->event, $execution->rule, $follower, $owner);
        }, 3);
        if (! $done) {
            $this->release(2);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $initial = CopyExecution::find($this->executionId);
        if (! $initial) {
            return;
        }

        DB::transaction(function () use ($initial): void {
            User::whereKey($initial->user_id)->lockForUpdate()->firstOrFail();
            $execution = CopyExecution::findOrFail($this->executionId);
            if ($execution->status !== 'pending' || $execution->dispatch_generation !== $this->generation) {
                return;
            }
            $execution->update(['status' => 'failed', 'reason' => 'queue_attempts_exhausted', 'processed_at' => now()]);
            AuditEntry::create(['user_id' => $execution->user_id, 'action' => 'execution.failed', 'context' => [
                'execution_id' => $execution->id,
                'reason' => 'queue_attempts_exhausted',
            ]]);
        }, 3);
    }
}
