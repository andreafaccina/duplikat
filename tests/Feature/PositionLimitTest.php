<?php

namespace Tests\Feature;

use App\Jobs\ProcessCopyExecution;
use App\Models\AuditEntry;
use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\CTraderCommand;
use App\Models\CTraderConnection;
use App\Models\CTraderCopy;
use App\Models\CTraderSymbol;
use App\Models\PaperPosition;
use App\Models\TerminalCommand;
use App\Models\TerminalCopy;
use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\EventIngestor;
use App\Trading\CTrader\ConnectionLease;
use App\Trading\CTrader\CTraderPositionLimit;
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\DemoCopier;
use App\Trading\PaperAdapter;
use App\Trading\Terminal\TerminalCoordinator;
use App\Trading\Terminal\TerminalDelivery;
use App\Trading\Terminal\TerminalPositionLimit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PositionLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_paper_limit_is_rechecked_after_enqueue_and_closes_remain_allowed_after_an_invalid_downgrade(): void
    {
        [$owner, $master, $follower] = $this->paperScenario();
        $first = $this->paperExecution($owner, $master, 'first');
        $next = $this->paperExecution($owner, $master, 'second');
        $follower->update(['max_open_positions' => 1]);
        $this->process($first);
        $this->process($next);

        $this->assertSame('simulated', $first->fresh()->status);
        $this->assertSame('max_open_positions_exceeded', $next->fresh()->reason);
        $this->assertDatabaseCount('billing_usages', 1);
        $this->assertDatabaseCount('paper_positions', 1);
        $follower->update(['max_open_positions' => 0]);
        $close = $this->paperExecution($owner, $master, 'first', 'close');
        $this->process($close);
        $this->assertSame('simulated', $close->fresh()->status);
        $this->assertSame('closed', PaperPosition::sole()->status);
        $invalid = $this->paperExecution($owner, $master, 'invalid');
        $this->process($invalid);
        $this->assertSame('invalid_position_limit_configuration', $invalid->fresh()->reason);
        $this->assertDatabaseCount('billing_usages', 1);
    }

    public function test_recovered_paper_open_uses_the_current_position_limit_and_unrestricted_legacy_rules_still_work(): void
    {
        [$owner, $master, $follower] = $this->paperScenario();
        $this->process($this->paperExecution($owner, $master, 'first'));
        $this->process($this->paperExecution($owner, $master, 'second'));
        $failed = $this->paperExecution($owner, $master, 'recovered');
        (new ProcessCopyExecution($failed->id))->failed(null);
        $follower->update(['max_open_positions' => 2]);

        $this->actingAs($owner)->postJson('/api/v1/paper-executions/'.$failed->id.'/retry', ['generation' => 1])->assertAccepted();
        (new ProcessCopyExecution($failed->id, 2))->handle(app(PaperAdapter::class));

        $this->assertSame('max_open_positions_exceeded', $failed->fresh()->reason);
        $this->assertDatabaseCount('billing_usages', 2);
        $this->assertDatabaseCount('paper_positions', 2);
    }

    public function test_terminal_planning_reserves_only_the_current_cycle_and_does_not_starve_after_a_cap_reduction(): void
    {
        [$owner, $master, $follower] = $this->terminalScenario();
        $master->snapshot->update(['positions' => [$this->source(), $this->source(['position_ref' => 'master-2', 'ticket' => '7002'])]]);
        $this->reconcile($owner);
        $this->assertSame(2, TerminalCommand::where('status', 'queued')->count());
        $follower->account->update(['max_open_positions' => 1]);

        $this->reconcile($owner);

        $this->assertSame(1, TerminalCommand::where('status', 'queued')->count());
        $this->assertSame('master-1', TerminalCommand::where('status', 'queued')->sole()->copy->source_position_ref);
        $this->assertDatabaseCount('billing_usages', 0);
        $this->assertNotNull($this->claim($follower));
        $this->assertDatabaseCount('billing_usages', 1);
    }

    public function test_terminal_claim_discards_cached_account_and_snapshot_before_counting_manual_positions(): void
    {
        [$owner, , $follower] = $this->terminalScenario();
        $this->reconcile($owner);
        $follower->load(['account', 'snapshot']);
        TradingAccount::whereKey($follower->trading_account_id)->update(['max_open_positions' => 1]);
        TerminalSnapshot::where('terminal_link_id', $follower->id)->update(['positions' => [$this->source(['symbol' => 'GBPUSD', 'position_ref' => 'manual', 'ticket' => '9001'])]]);

        $result = DB::transaction(fn (): ?string => app(TerminalDelivery::class)->claim($follower));

        $this->assertNull($result);
        $this->assertSame('max_open_positions_exceeded', TerminalCommand::sole()->error_code);
        $this->assertSame('cancelled', TerminalCommand::sole()->status);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public function test_terminal_candidate_is_not_its_own_reservation_and_existing_close_and_protection_ignore_the_cap(): void
    {
        [$owner, $master, $follower] = $this->terminalScenario();
        $follower->account->update(['max_open_positions' => 1]);
        $this->reconcile($owner);
        $this->assertNotNull($this->claim($follower));
        $open = TerminalCommand::sole();
        $remote = $this->source(['ticket' => '9001', 'position_ref' => 'remote', 'volume_micros' => $open->requested_volume_micros,
            'magic' => $open->magic, 'comment' => 'DK:'.substr($open->command_id, 0, 24)]);
        $follower->snapshot->update(['positions' => [$remote]]);
        $this->reconcile($owner);
        $follower->account->update(['max_open_positions' => 0]);
        $master->snapshot->update(['positions' => [$this->source(['volume_micros' => 50000])]]);
        $this->reconcile($owner);
        $this->assertNotNull($this->claim($follower));
        $partial = TerminalCommand::where('kind', 'close')->sole();
        $this->assertSame(50000, $partial->requested_volume_micros);
        $partial->update(['status' => 'filled']);
        $follower->snapshot->update(['positions' => [[...$remote, 'volume_micros' => 50000]]]);
        $master->snapshot->update(['positions' => [$this->source(['volume_micros' => 50000, 'stop_loss' => '1.05'])]]);
        $this->reconcile($owner);
        $this->assertNotNull($this->claim($follower));
        $amend = TerminalCommand::where('kind', 'amend')->sole();
        $this->assertSame('dispatched', $amend->status);
        $amend->update(['status' => 'filled']);
        $master->snapshot->update(['positions' => []]);
        $this->reconcile($owner);
        $this->assertNotNull($this->claim($follower));
        $this->assertSame('dispatched', TerminalCommand::where('kind', 'close')->orderByDesc('id')->firstOrFail()->status);
        $this->assertDatabaseCount('billing_usages', 1);
    }

    public function test_terminal_counts_ghosts_and_unverified_intents_but_deduplicates_an_observed_command_identity(): void
    {
        [$owner, , $follower, $rule] = $this->terminalScenario();
        $copy = TerminalCopy::factory()->create(['user_id' => $owner->id, 'copy_rule_id' => $rule->id]);
        $command = TerminalCommand::factory()->create(['user_id' => $owner->id, 'terminal_link_id' => $follower->id, 'terminal_copy_id' => $copy->id,
            'status' => 'unknown', 'magic' => 123456]);
        $counter = app(TerminalPositionLimit::class);
        $this->assertSame(1, $counter->occupied($follower->fresh()->load('snapshot'), 0, 10));
        $remote = $this->source(['ticket' => '9001', 'position_ref' => 'remote', 'magic' => $command->magic,
            'comment' => 'DK:'.substr($command->command_id, 0, 24)]);
        $follower->snapshot->update(['positions' => [$remote]]);
        $this->assertSame(1, $counter->occupied($follower->fresh()->load('snapshot'), 0, 10));
        $command->update(['status' => 'filled']);
        $copy->update(['status' => 'open', 'follower_volume_micros' => 100000, 'follower_ticket' => '9001', 'follower_position_ref' => 'remote']);
        $this->assertSame(1, $counter->occupied($follower->fresh()->load('snapshot'), 0, 10));
        $follower->snapshot->update(['positions' => []]);
        $this->assertSame(1, $counter->occupied($follower->fresh()->load('snapshot'), 0, 10));
        $this->assertSame(1, $counter->occupied($follower->fresh()->load('snapshot'), $copy->id, 10));
        $foreign = TerminalCopy::factory()->create(['status' => 'open', 'follower_volume_micros' => 100000]);
        $this->assertSame(1, $counter->occupied($follower->fresh()->load('snapshot'), 0, 10));
        $this->assertNotSame($owner->id, $foreign->user_id);
    }

    public function test_terminal_ambiguous_duplicate_matches_reserve_an_additional_slot(): void
    {
        [$owner, , $follower, $rule] = $this->terminalScenario();
        $copy = TerminalCopy::factory()->create(['user_id' => $owner->id, 'copy_rule_id' => $rule->id]);
        $command = TerminalCommand::factory()->create(['user_id' => $owner->id, 'terminal_link_id' => $follower->id, 'terminal_copy_id' => $copy->id,
            'status' => 'dispatched', 'magic' => 123456]);
        $remote = $this->source(['ticket' => '9001', 'position_ref' => 'remote', 'magic' => $command->magic,
            'comment' => 'DK:'.substr($command->command_id, 0, 24)]);
        $follower->snapshot->update(['positions' => [$remote, [...$remote, 'ticket' => '9002', 'position_ref' => 'ambiguous']]]);

        $this->assertSame(3, app(TerminalPositionLimit::class)->occupied($follower->fresh()->load('snapshot'), 0, 10));
    }

    public function test_ctrader_counts_manual_positions_and_does_not_replay_excluded_openings_after_the_limit_is_removed(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        TradingAccount::whereKey($rule->follower_account_id)->update(['max_open_positions' => 1]);
        $broker->positions['102']['8001'] = $this->brokerPosition('8001');

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(0, $broker->opens);
        $this->assertSame('max_open_positions_exceeded', AuditEntry::where('action', 'ctrader.copy_ignored')->sole()->context['reason']);
        TradingAccount::whereKey($rule->follower_account_id)->update(['max_open_positions' => null]);
        $this->cycle($connection, $broker, $lease);
        $this->assertSame(0, $broker->opens);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public function test_ctrader_rechecks_the_current_limit_before_dispatch_and_allows_existing_positions_to_close(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        TradingAccount::whereKey($rule->follower_account_id)->update(['max_open_positions' => 1]);
        $this->cycle($connection, $broker, $lease);
        $this->assertSame(1, $broker->opens);
        TradingAccount::whereKey($rule->follower_account_id)->update(['max_open_positions' => 0]);
        $broker->positions['101']['7001']['tradeData']['volume'] = 500000;
        $this->cycle($connection, $broker, $lease);
        $this->assertSame(1, $broker->closes);
        $broker->positions['101']['7001']['stopLoss'] = 1.05;
        $this->cycle($connection, $broker, $lease);
        $this->assertSame(1, $broker->amends);
        $broker->positions['101'] = [];
        $this->cycle($connection, $broker, $lease);
        $this->assertSame(2, $broker->closes);
        $this->assertDatabaseCount('billing_usages', 1);
    }

    public function test_ctrader_uses_a_fresh_limit_when_it_changes_after_the_snapshot_was_observed(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        $broker->afterSnapshot = fn () => TradingAccount::whereKey($rule->follower_account_id)->update(['max_open_positions' => 0]);

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(0, $broker->opens);
        $this->assertSame('invalid_position_limit_configuration', AuditEntry::where('action', 'ctrader.copy_ignored')->sole()->context['reason']);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    #[DataProvider('pendingStatuses')]
    public function test_ctrader_reserves_unresolved_opening_intents_and_excludes_the_current_candidate(string $status): void
    {
        [$connection, , , $rule] = $this->ctraderScenario();
        $copy = CTraderCopy::factory()->create(['user_id' => $connection->user_id, 'copy_rule_id' => $rule->id]);
        CTraderCommand::factory()->create(['user_id' => $connection->user_id, 'ctrader_connection_id' => $connection->id,
            'ctrader_copy_id' => $copy->id, 'status' => $status]);
        $follower = TradingAccount::findOrFail($rule->follower_account_id);
        $counter = app(CTraderPositionLimit::class);

        $this->assertSame(1, $counter->occupied($follower, 0, [], 10));
        $this->assertSame(0, $counter->occupied($follower, $copy->id, [], 10));
    }

    public static function pendingStatuses(): array
    {
        return array_map(fn (string $status): array => [$status], ['prepared', 'submitting', 'submitted', 'accepted', 'partially_filled', 'unknown']);
    }

    public function test_ctrader_ghosts_and_verified_intents_share_a_slot_but_two_unverified_commands_do_not(): void
    {
        [$connection, , , $rule] = $this->ctraderScenario();
        $copy = CTraderCopy::factory()->create(['user_id' => $connection->user_id, 'copy_rule_id' => $rule->id, 'status' => 'open',
            'follower_position_id' => '9001', 'target_broker_symbol_id' => '1', 'source_side' => 1, 'follower_volume' => 100000]);
        $command = CTraderCommand::factory()->create(['user_id' => $connection->user_id, 'ctrader_connection_id' => $connection->id,
            'ctrader_copy_id' => $copy->id, 'status' => 'unknown', 'broker_position_id' => '9001']);
        $counter = app(CTraderPositionLimit::class);
        $follower = TradingAccount::findOrFail($rule->follower_account_id);
        $remote = $this->brokerPosition('9001');
        $remote['tradeData']['label'] = 'dk-'.$command->command_id;

        $this->assertSame(1, $counter->occupied($follower, 0, [$remote], 10));
        $this->assertSame(1, $counter->occupied($follower, 0, [], 10));
        $this->assertSame(1, $counter->occupied($follower, $copy->id, [], 10));
        $copy->update(['follower_volume' => 0, 'follower_position_id' => null]);
        $command->update(['broker_position_id' => null]);
        CTraderCommand::factory()->create(['user_id' => $connection->user_id, 'ctrader_connection_id' => $connection->id,
            'ctrader_copy_id' => $copy->id, 'status' => 'submitted']);
        $this->assertSame(2, $counter->occupied($follower, 0, [], 10));
    }

    public function test_position_limit_migration_refuses_to_remove_configured_limits(): void
    {
        [, , $follower] = $this->paperScenario();
        $follower->update(['max_open_positions' => 1]);
        $migration = require database_path('migrations/2026_12_06_163301_add_max_open_positions_to_trading_accounts.php');
        try {
            $migration->down();
            $this->fail('A configured risk limit cannot silently disappear.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('configured', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('trading_accounts', 'max_open_positions'));
        $this->assertSame(1, $follower->fresh()->max_open_positions);
    }

    private function paperScenario(): array
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $accounts = [];
        foreach (['master', 'follower'] as $name) {
            $accounts[] = TradingAccount::create(['user_id' => $owner->id, 'name' => $name, 'platform' => 'paper', 'broker' => 'Paper', 'login' => $name])->refresh();
        }
        CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $accounts[0]->id, 'follower_account_id' => $accounts[1]->id, 'symbols' => ['EURUSD']]);

        return [$owner, ...$accounts];
    }

    private function paperExecution(User $owner, TradingAccount $master, string $reference, string $kind = 'open'): CopyExecution
    {
        [$event] = app(EventIngestor::class)->ingest($owner->id, ['event_id' => (string) Str::uuid(), 'master_account_id' => $master->id,
            'position_ref' => $reference, 'kind' => $kind, 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000]);

        return CopyExecution::where('trade_event_id', $event->id)->sole();
    }

    private function process(CopyExecution $execution): void
    {
        (new ProcessCopyExecution($execution->id))->handle(app(PaperAdapter::class));
    }

    private function terminalScenario(): array
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $master = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
        $follower = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $master->id, 'positions' => [$this->source()]]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $follower->id]);
        $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->trading_account_id,
            'follower_account_id' => $follower->trading_account_id, 'symbols' => ['EURUSD'], 'created_at' => now()->subSeconds(5)]);

        return [$owner, $master, $follower, $rule];
    }

    private function source(array $changes = []): array
    {
        return [...['position_ref' => 'master-1', 'ticket' => '7001', 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000,
            'opened_at' => now()->subSecond()->getTimestampMs(), 'stop_loss' => '0', 'take_profit' => '0', 'magic' => 0, 'comment' => ''], ...$changes];
    }

    private function reconcile(User $owner): void
    {
        DB::transaction(function () use ($owner): void {
            User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
            app(TerminalCoordinator::class)->reconcile($owner->id);
        });
    }

    private function claim(TerminalLink $follower): ?string
    {
        return DB::transaction(function () use ($follower): ?string {
            User::whereKey($follower->user_id)->lockForUpdate()->firstOrFail();
            $current = TerminalLink::whereKey($follower->id)->lockForUpdate()->firstOrFail();

            return app(TerminalDelivery::class)->claim($current);
        });
    }

    private function ctraderScenario(): array
    {
        $this->freezeTime();
        $connection = CTraderConnection::factory()->create();
        $accounts = [];
        foreach (['101', '102'] as $brokerId) {
            $account = TradingAccount::create(['user_id' => $connection->user_id, 'ctrader_connection_id' => $connection->id,
                'name' => 'Demo '.$brokerId, 'login' => $brokerId, 'broker_account_id' => $brokerId, 'platform' => 'ctrader',
                'mode' => 'ctrader_demo', 'broker' => 'Demo', 'account_type' => 'HEDGED']);
            CTraderSymbol::factory()->create(['trading_account_id' => $account->id]);
            $accounts[] = $account;
        }
        $rule = CopyRule::create(['user_id' => $connection->user_id, 'master_account_id' => $accounts[0]->id, 'follower_account_id' => $accounts[1]->id,
            'symbols' => ['EURUSD'], 'created_at' => now()->subSeconds(5)]);
        $broker = new PositionLimitBrokerFake;
        $broker->positions['101']['7001'] = $this->brokerPosition('7001');
        $broker->positions['101']['7001']['tradeData']['openTimestamp'] = now()->subSecond()->getTimestampMs();
        $lease = (string) Str::uuid();
        $this->assertTrue(app(ConnectionLease::class)->acquire($connection->id, $lease));

        return [$connection, $broker, $lease, $rule];
    }

    private function brokerPosition(string $id): array
    {
        return ['positionId' => (int) $id, 'positionStatus' => 1, 'tradeData' => ['symbolId' => 1, 'tradeSide' => 1, 'volume' => 1000000]];
    }

    private function cycle(CTraderConnection $connection, PositionLimitBrokerFake $broker, string $lease): void
    {
        app(DemoCopier::class)->cycle($connection, $broker, 'fake-token', $lease);
    }
}

class PositionLimitBrokerFake implements DemoClientContract
{
    public array $positions = ['101' => [], '102' => []];

    public int $opens = 0;

    public int $closes = 0;

    public int $amends = 0;

    public ?\Closure $afterSnapshot = null;

    public function connect(): void {}

    public function close(): void {}

    public function drain(): void {}

    public function waitForEvents(float $timeoutSeconds): array
    {
        return [];
    }

    public function request(int $type, array $payload, int $expectedType, ?string $messageId = null): array
    {
        $account = (string) $payload['ctidTraderAccountId'];
        if ($type === 2102) {
            return ['ctidTraderAccountId' => $payload['ctidTraderAccountId']];
        }
        if ($type === 2124) {
            if ($account === '102') {
                $callback = $this->afterSnapshot;
                $this->afterSnapshot = null;
                $callback?->__invoke();
            }

            return ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'position' => array_values($this->positions[$account]), 'order' => []];
        }
        if ($type === 2106) {
            $this->opens++;
            $position = ['positionId' => 9000 + $this->opens, 'positionStatus' => 1,
                'tradeData' => ['symbolId' => $payload['symbolId'], 'tradeSide' => $payload['tradeSide'], 'volume' => $payload['volume'], 'label' => $payload['label']]];
        } elseif ($type === 2110) {
            $this->amends++;
            $position = [...$this->positions[$account][(string) $payload['positionId']], 'stopLoss' => $payload['stopLoss'], 'takeProfit' => $payload['takeProfit']];
        } elseif ($type === 2111) {
            $this->closes++;
            $position = $this->positions[$account][(string) $payload['positionId']];
            $position['tradeData']['volume'] -= $payload['volume'];
            $position['positionStatus'] = $position['tradeData']['volume'] === 0 ? 2 : 1;
        } else {
            throw new RuntimeException('Unexpected position limit test request: '.$type);
        }
        if ($position['positionStatus'] === 2) {
            unset($this->positions[$account][(string) $position['positionId']]);
        } else {
            $this->positions[$account][(string) $position['positionId']] = $position;
        }

        return ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'position' => $position, 'order' => ['orderId' => 8001]];
    }
}
