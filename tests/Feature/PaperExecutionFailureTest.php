<?php

namespace Tests\Feature;

use App\Jobs\ProcessCopyExecution;
use App\Models\AuditEntry;
use App\Models\BillingUsage;
use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\EventIngestor;
use App\Trading\PaperAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PaperExecutionFailureTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{User, TradingAccount} */
    private function scenario(): array
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $accounts = [];
        foreach (['master', 'follower'] as $name) {
            $accounts[] = TradingAccount::create(['user_id' => $owner->id, 'name' => $name, 'login' => $name, 'broker' => 'Paper', 'platform' => 'paper'])->refresh();
        }
        CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $accounts[0]->id, 'follower_account_id' => $accounts[1]->id, 'symbols' => ['EURUSD']]);

        return [$owner, $accounts[0]];
    }

    private function ingest(User $owner, TradingAccount $master, string $kind = 'open'): CopyExecution
    {
        [$event] = app(EventIngestor::class)->ingest($owner->id, ['event_id' => (string) Str::uuid(), 'master_account_id' => $master->id,
            'position_ref' => 'position_1', 'kind' => $kind, 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000]);

        return CopyExecution::where('trade_event_id', $event->id)->sole();
    }

    public function test_real_queue_exhaustion_marks_paper_failure_once_without_exposing_exception_details(): void
    {
        [$owner, $master] = $this->scenario();
        $execution = $this->ingest($owner, $master);
        DB::table('jobs')->where('queue', 'copy')->update(['attempts' => 30]);

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'copy', '--once' => true])->assertSuccessful();

        $this->assertDatabaseHas('copy_executions', ['id' => $execution->id, 'status' => 'failed', 'reason' => 'queue_attempts_exhausted', 'processed_at' => now()]);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertDatabaseCount('paper_positions', 0);
        $this->assertDatabaseCount('billing_usages', 0);
        $job = new ProcessCopyExecution($execution->id);
        $job->failed(new RuntimeException('PRIVATE_PROVIDER_CREDENTIAL'));
        $audit = AuditEntry::where('action', 'execution.failed')->sole();
        $this->assertSame($owner->id, $audit->user_id);
        $this->assertSameJsonObject(['execution_id' => $execution->id, 'reason' => 'queue_attempts_exhausted'], $audit->context);
        $this->actingAs($owner)->getJson('/api/v1/overview')->assertOk()->assertJsonPath('stats.failed', 1)->assertJsonPath('stats.pending', 0);
        $this->getJson('/api/v1/executions')->assertOk()->assertJsonPath('data.0.reason', 'queue_attempts_exhausted')->assertDontSee('PRIVATE_PROVIDER_CREDENTIAL');
    }

    public static function completedStatuses(): array
    {
        return ['simulated' => [false, 'simulated', null], 'rejected' => [true, 'rejected', 'global_pause']];
    }

    #[DataProvider('completedStatuses')]
    public function test_a_late_failure_callback_preserves_a_completed_execution(bool $paused, string $status, ?string $reason): void
    {
        [$owner, $master] = $this->scenario();
        $owner->forceFill(['copy_paused' => $paused])->save();
        $execution = $this->ingest($owner, $master);
        $job = new ProcessCopyExecution($execution->id);
        $job->handle(app(PaperAdapter::class));

        $job->failed(new RuntimeException('Late duplicate failure'));

        $this->assertDatabaseHas('copy_executions', ['id' => $execution->id, 'status' => $status, 'reason' => $reason]);
        $this->assertDatabaseMissing('audit_entries', ['action' => 'execution.failed']);
        $this->assertSame($paused ? 0 : 1, BillingUsage::where('status', 'consumed')->count());
    }

    public function test_a_failed_open_is_not_replayed_and_does_not_leave_its_close_waiting(): void
    {
        [$owner, $master] = $this->scenario();
        $open = $this->ingest($owner, $master);
        $job = new ProcessCopyExecution($open->id);
        $job->failed(null);
        $close = $this->ingest($owner, $master, 'close');

        $job->handle(app(PaperAdapter::class));
        (new ProcessCopyExecution($close->id))->handle(app(PaperAdapter::class));

        $this->assertDatabaseHas('copy_executions', ['id' => $open->id, 'status' => 'failed']);
        $this->assertDatabaseHas('copy_executions', ['id' => $close->id, 'status' => 'rejected', 'reason' => 'no_open_position']);
        $this->assertDatabaseCount('paper_positions', 0);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public function test_a_failed_close_preserves_the_open_position_and_consumed_quota_for_review(): void
    {
        [$owner, $master] = $this->scenario();
        $open = $this->ingest($owner, $master);
        (new ProcessCopyExecution($open->id))->handle(app(PaperAdapter::class));
        $close = $this->ingest($owner, $master, 'close');

        (new ProcessCopyExecution($close->id))->failed(null);

        $this->assertDatabaseHas('copy_executions', ['id' => $close->id, 'status' => 'failed']);
        $this->assertDatabaseHas('paper_positions', ['status' => 'open', 'volume_micros' => 100000]);
        $this->assertDatabaseHas('billing_usages', ['user_id' => $owner->id, 'status' => 'consumed']);
        $this->assertDatabaseCount('paper_positions', 1);
    }
}
