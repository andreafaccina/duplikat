<?php

namespace Tests\Feature;

use App\Jobs\ProcessCopyExecution;
use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\TradeEvent;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\EventIngestor;
use App\Trading\PaperAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class CopyTradingTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected TradingAccount $master;

    protected TradingAccount $follower;

    protected CopyRule $rule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->owner = User::factory()->create();
        $this->actingAs($this->owner);
        $this->master = $this->account('Master');
        $this->follower = $this->account('Follower');
        $this->rule = CopyRule::create(['user_id' => $this->owner->id, 'master_account_id' => $this->master->id, 'follower_account_id' => $this->follower->id, 'multiplier_bps' => 10000, 'symbols' => ['EURUSD']]);
    }

    private function account(string $name): TradingAccount
    {
        return TradingAccount::create(['user_id' => $this->owner->id, 'name' => $name, 'platform' => 'mt5', 'broker' => 'Demo', 'login' => $name]);
    }

    private function payload(array $changes = []): array
    {
        return [...['event_id' => (string) Str::uuid(), 'master_account_id' => $this->master->id, 'position_ref' => 'position-1', 'kind' => 'open', 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000], ...$changes];
    }

    private function ingest(array $changes = []): TradeEvent
    {
        return app(EventIngestor::class)->ingest($this->owner->id, $this->payload($changes))[0];
    }

    private function process(TradeEvent $event): CopyExecution
    {
        $execution = CopyExecution::where('trade_event_id', $event->id)->firstOrFail();
        (new ProcessCopyExecution($execution->id))->handle(app(PaperAdapter::class));

        return $execution->fresh();
    }

    public function test_session_auth_and_registration_validation(): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/overview')->assertUnauthorized();
        $this->postJson('/api/v1/register', ['name' => 'New', 'email' => 'new@example.com', 'password' => 'short', 'password_confirmation' => 'short'])->assertUnprocessable();
        $this->postJson('/api/v1/register', ['name' => 'New', 'email' => 'new@example.com', 'password' => 'LongPassword123!', 'password_confirmation' => 'LongPassword123!'])->assertCreated()->assertJsonMissingPath('user.password');
        $this->getJson('/api/v1/overview')->assertOk()->assertJsonPath('stats.accounts', 0);
        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->postJson('/api/v1/login', ['email' => 'new@example.com', 'password' => 'incorrect'])->assertUnprocessable();
        $this->postJson('/api/v1/login', ['email' => 'new@example.com', 'password' => 'LongPassword123!'])->assertOk();
    }

    public function test_open_is_durable_and_real_queue_worker_executes_it(): void
    {
        $this->postJson('/api/v1/paper-events', $this->payload())->assertAccepted();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('paper_positions', 0);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'copy', '--once' => true, '--tries' => 1])->assertExitCode(0);
        $this->assertDatabaseHas('copy_executions', ['status' => 'simulated', 'volume_micros' => 100000]);
        $this->assertDatabaseHas('paper_positions', ['status' => 'open']);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_replay_is_idempotent_and_payload_conflict_is_rejected(): void
    {
        $payload = $this->payload();
        $this->postJson('/api/v1/paper-events', $payload)->assertAccepted();
        $this->postJson('/api/v1/paper-events', array_reverse($payload, true))->assertOk()->assertJsonPath('replayed', true);
        $this->postJson('/api/v1/paper-events', [...$payload, 'volume_micros' => 200000])->assertConflict();
        $this->assertDatabaseCount('trade_events', 1);
        $this->assertDatabaseCount('jobs', 1);
        $this->process(TradeEvent::first());
        $this->process(TradeEvent::first());
        $this->assertDatabaseCount('paper_positions', 1);
    }

    public function test_lot_rounding_uses_integer_floor_and_original_volume_for_close(): void
    {
        $this->rule->update(['multiplier_bps' => 3333]);
        $open = $this->ingest(['volume_micros' => 100000]);
        $this->assertSame(30000, $this->process($open)->volume_micros);
        $close = $this->ingest(['kind' => 'close']);
        $this->rule->update(['multiplier_bps' => 90000]);
        $this->assertSame(30000, $this->process($close)->volume_micros);
        $this->assertDatabaseHas('paper_positions', ['status' => 'closed', 'volume_micros' => 30000]);
    }

    public function test_close_waits_for_pending_open_and_can_be_reprocessed(): void
    {
        $open = $this->ingest();
        $close = $this->ingest(['kind' => 'close']);
        $this->assertSame('pending', $this->process($close)->status);
        $this->process($open);
        $this->assertSame('simulated', $this->process($close)->status);
        $this->assertDatabaseHas('paper_positions', ['status' => 'closed']);
    }

    public function test_pause_rechecked_at_execution_and_close_allowed_when_paused(): void
    {
        $this->process($this->ingest());
        $pending = $this->ingest(['position_ref' => 'position-2']);
        $this->putJson('/api/v1/copy-pause', ['paused' => true])->assertOk();
        $this->assertSame('global_pause', $this->process($pending)->reason);
        $this->rule->update(['enabled' => false]);
        $this->follower->update(['status' => 'paused']);
        $this->assertSame('simulated', $this->process($this->ingest(['kind' => 'close']))->status);
        $this->assertDatabaseHas('paper_positions', ['status' => 'closed']);
    }

    public function test_volume_and_aggregate_exposure_limits(): void
    {
        $this->follower->update(['max_order_micros' => 200000, 'max_exposure_micros' => 200000]);
        $this->assertSame('max_order_exceeded', $this->process($this->ingest(['volume_micros' => 300000]))->reason);
        $this->assertSame('simulated', $this->process($this->ingest(['position_ref' => 'p2', 'volume_micros' => 150000]))->status);
        $this->assertSame('max_exposure_exceeded', $this->process($this->ingest(['position_ref' => 'p3', 'volume_micros' => 100000]))->reason);
        $this->assertDatabaseCount('paper_positions', 1);
    }

    public function test_symbol_filter_and_below_minimum_volume(): void
    {
        $this->assertSame('symbol_filtered', $this->process($this->ingest(['symbol' => 'GBPUSD']))->reason);
        $this->rule->update(['multiplier_bps' => 1]);
        $this->assertSame('below_minimum_volume', $this->process($this->ingest(['position_ref' => 'p2']))->reason);
        $this->assertDatabaseCount('paper_positions', 0);
    }

    public function test_foreign_tenant_data_is_not_visible_or_mutable(): void
    {
        $this->ingest();
        $this->actingAs(User::factory()->create());
        $this->getJson('/api/v1/overview')->assertOk()->assertJsonCount(0, 'accounts')->assertJsonCount(0, 'rules');
        $this->getJson('/api/v1/accounts')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/executions')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/audit')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson('/api/v1/accounts/'.$this->master->id, ['status' => 'paused'])->assertNotFound();
        $this->patchJson('/api/v1/rules/'.$this->rule->id, ['enabled' => false])->assertNotFound();
        $this->postJson('/api/v1/paper-events', $this->payload())->assertNotFound();
        $this->postJson('/api/v1/rules', ['master_account_id' => $this->master->id, 'follower_account_id' => $this->follower->id, 'multiplier_bps' => 10000, 'symbols' => ['EURUSD']])->assertNotFound();
    }

    public function test_cycles_duplicate_follower_and_self_copy_are_rejected(): void
    {
        $third = $this->account('Third');
        $base = ['multiplier_bps' => 10000, 'symbols' => ['EURUSD']];
        foreach ([[$this->follower->id, $third->id], [$third->id, $this->master->id], [$third->id, $this->follower->id], [$third->id, $third->id]] as [$master, $follower]) {
            $this->postJson('/api/v1/rules', [...$base, 'master_account_id' => $master, 'follower_account_id' => $follower])->assertUnprocessable();
        }
    }

    public function test_close_without_open_or_with_wrong_volume_is_invalid(): void
    {
        $this->postJson('/api/v1/paper-events', $this->payload(['kind' => 'close']))->assertUnprocessable();
        $this->ingest();
        $this->postJson('/api/v1/paper-events', $this->payload(['kind' => 'close', 'volume_micros' => 200000]))->assertUnprocessable();
        $this->postJson('/api/v1/paper-events', $this->payload())->assertUnprocessable();
        $this->assertDatabaseCount('trade_events', 1);
    }

    public function test_late_follower_does_not_receive_existing_position_close(): void
    {
        $this->ingest();
        $third = $this->account('Third');
        CopyRule::create(['user_id' => $this->owner->id, 'master_account_id' => $this->master->id, 'follower_account_id' => $third->id, 'multiplier_bps' => 10000, 'symbols' => ['EURUSD']]);
        $close = $this->ingest(['kind' => 'close']);
        $this->assertSame(1, CopyExecution::where('trade_event_id', $close->id)->count());
    }

    public function test_queue_failure_rolls_back_event_executions_and_audit(): void
    {
        Queue::createPayloadUsing(fn () => throw new \RuntimeException('Queue failure'));
        try {
            $this->ingest();
            $this->fail('Expected queue failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('Queue failure', $e->getMessage());
        } finally {
            Queue::createPayloadUsing(null);
        }
        foreach (['trade_events', 'copy_executions', 'jobs', 'audit_entries'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_account_limits_and_modes_cannot_be_bypassed_by_input(): void
    {
        $body = ['name' => 'Another', 'platform' => 'ctrader', 'broker' => 'Demo', 'login' => 'new', 'max_order_micros' => 1000000, 'max_exposure_micros' => 5000000, 'mode' => 'live', 'user_id' => 999];
        $this->postJson('/api/v1/accounts', $body)->assertCreated()->assertJsonPath('mode', 'paper')->assertJsonPath('user_id', $this->owner->id);
        $this->postJson('/api/v1/accounts', $body)->assertUnprocessable();
        $this->patchJson('/api/v1/accounts/'.$this->follower->id, ['max_order_micros' => 9000000])->assertUnprocessable();
        $this->assertDatabaseCount('trading_accounts', 3);
    }

    public function test_overview_exposes_original_master_volume_for_full_close(): void
    {
        $this->rule->update(['multiplier_bps' => 5000]);
        $this->process($this->ingest());
        $this->getJson('/api/v1/overview')->assertOk()->assertJsonPath('positions.0.master_volume_micros', 100000)->assertJsonPath('positions.0.volume_micros', 50000);
    }
}
