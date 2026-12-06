<?php

namespace Tests\Feature;

use App\Jobs\ProcessCopyExecution;
use App\Models\AuditEntry;
use App\Models\BillingUsagePeriod;
use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\CTraderCommand;
use App\Models\CTraderConnection;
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
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\DemoCopier;
use App\Trading\PaperAdapter;
use App\Trading\SymbolExposureLimit;
use App\Trading\Terminal\TerminalCoordinator;
use App\Trading\Terminal\TerminalDelivery;
use App\Trading\Terminal\TerminalSymbolExposure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SymbolExposureLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_null_limit_and_an_oversized_open_never_invoke_the_exposure_query(): void
    {
        $account = new TradingAccount;
        $calculator = app(SymbolExposureLimit::class);
        $unexpected = function (): never {
            throw new RuntimeException('Exposure callback must remain lazy');
        };
        $this->assertNull($calculator->rejection($account, 100000, $unexpected));
        $account->forceFill(['max_symbol_exposure_micros' => 10000]);
        $this->assertSame('max_symbol_exposure_exceeded', $calculator->rejection($account, 20000, $unexpected));
        $this->assertNull($calculator->rejection($account, 10000, fn (int $budget): int => 0));
    }

    #[DataProvider('invalidLimits')]
    public function test_invalid_persisted_limits_fail_closed_before_reading_exposure(mixed $value): void
    {
        $account = (new TradingAccount)->forceFill(['max_symbol_exposure_micros' => $value]);
        $this->assertSame('symbol_exposure_limit_invalid', app(SymbolExposureLimit::class)->rejection($account, 100000, function (): never {
            throw new RuntimeException('Invalid limits must not query exposure');
        }));
    }

    public static function invalidLimits(): array
    {
        return [[0], [9999], [1000000001], [-1], [1.5], [true], ['1e5'], ['010000']];
    }

    public function test_paper_counts_gross_same_symbol_volume_and_excludes_other_closed_and_foreign_positions(): void
    {
        [$owner, $master, $follower, $rule] = $this->paperScenario();
        $follower->update(['max_symbol_exposure_micros' => 200000]);
        foreach ([['EURUSD', 100000, 'open'], ['GBPUSD', 500000, 'open'], ['eurusd', 500000, 'open'], ['EURUSD', 500000, 'closed']] as $index => [$symbol, $volume, $status]) {
            PaperPosition::create(['user_id' => $owner->id, 'copy_rule_id' => $rule->id, 'follower_account_id' => $follower->id,
                'position_ref' => 'manual-'.$index, 'symbol' => $symbol, 'side' => 'sell', 'volume_micros' => $volume, 'status' => $status]);
        }
        [$foreignOwner, , $foreignFollower, $foreignRule] = $this->paperScenario();
        PaperPosition::create(['user_id' => $foreignOwner->id, 'copy_rule_id' => $foreignRule->id, 'follower_account_id' => $foreignFollower->id,
            'position_ref' => 'foreign', 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 500000, 'status' => 'open']);
        $first = $this->paperExecution($owner, $master, 'first');
        $second = $this->paperExecution($owner, $master, 'second');
        $this->process($first);
        $this->process($second);

        $this->assertSame('simulated', $first->fresh()->status);
        $this->assertSame('max_symbol_exposure_exceeded', $second->fresh()->reason);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertDatabaseCount('billing_usages', 1);
    }

    public function test_paper_uses_the_current_limit_after_enqueue_and_closes_after_an_invalid_limit(): void
    {
        [$owner, $master, $follower] = $this->paperScenario();
        $first = $this->paperExecution($owner, $master, 'first');
        $second = $this->paperExecution($owner, $master, 'second');
        $follower->update(['max_symbol_exposure_micros' => 100000]);
        $this->process($first);
        $this->process($second);
        $this->assertSame('max_symbol_exposure_exceeded', $second->fresh()->reason);
        $follower->update(['max_symbol_exposure_micros' => 0]);
        $this->process($this->paperExecution($owner, $master, 'first', 'close'));
        $this->assertSame('closed', PaperPosition::sole()->status);
        $third = $this->paperExecution($owner, $master, 'invalid');
        $this->process($third);
        $this->assertSame('symbol_exposure_limit_invalid', $third->fresh()->reason);
        $this->assertDatabaseCount('billing_usages', 1);
    }

    public function test_terminal_counts_gross_manual_volume_on_the_exact_follower_alias(): void
    {
        [$owner, , $follower] = $this->terminalScenario(aliases: true);
        $follower->account->update(['max_symbol_exposure_micros' => 150000]);
        $follower->snapshot->update(['positions' => [$this->source(['symbol' => 'EURUSD.a', 'side' => 'sell', 'position_ref' => 'manual', 'ticket' => '9001'])]]);

        $this->reconcile($owner);

        $this->assertDatabaseCount('terminal_commands', 0);
        $this->assertSame('max_symbol_exposure_exceeded', AuditEntry::where('action', 'terminal.copy_ignored')->sole()->context['reason']);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public function test_terminal_does_not_merge_different_aliases_or_case_variants_into_the_requested_symbol(): void
    {
        [$owner, , $follower] = $this->terminalScenario(aliases: true);
        $follower->account->update(['max_symbol_exposure_micros' => 100000]);
        $follower->snapshot->update(['positions' => [
            $this->source(['symbol' => 'EURUSD.A', 'position_ref' => 'case', 'ticket' => '9001']),
            $this->source(['symbol' => 'EURUSD', 'position_ref' => 'canonical', 'ticket' => '9002']),
            $this->source(['symbol' => 'GBPUSD', 'position_ref' => 'other', 'ticket' => '9003']),
        ]]);
        $this->reconcile($owner);

        $this->assertNotNull($this->claim($follower));
        $this->assertSame('EURUSD.a', TerminalCommand::sole()->payload['symbol']);
        $this->assertDatabaseCount('billing_usages', 1);
    }

    public function test_terminal_planned_opens_reserve_symbol_volume_and_the_candidate_is_not_counted_twice(): void
    {
        [$owner, $master, $follower] = $this->terminalScenario();
        $follower->account->update(['max_symbol_exposure_micros' => 100000]);
        $master->snapshot->update(['positions' => [$this->source(), $this->source(['position_ref' => 'master-2', 'ticket' => '7002', 'side' => 'sell'])]]);

        $this->reconcile($owner);

        $this->assertSame(1, TerminalCommand::where('status', 'queued')->count());
        $this->assertSame('max_symbol_exposure_exceeded', AuditEntry::where('action', 'terminal.copy_ignored')->sole()->context['reason']);
        $this->assertNotNull($this->claim($follower));
        $this->assertSame(100000, TerminalCommand::sole()->requested_volume_micros);
        $this->assertDatabaseCount('billing_usages', 1);
    }

    public function test_terminal_delivery_reloads_the_limit_and_snapshot_before_reserving_quota(): void
    {
        [$owner, , $follower] = $this->terminalScenario();
        $this->reconcile($owner);
        $follower->load(['account', 'snapshot']);
        TradingAccount::whereKey($follower->trading_account_id)->update(['max_symbol_exposure_micros' => 150000]);
        TerminalSnapshot::where('terminal_link_id', $follower->id)->update(['positions' => [$this->source(['side' => 'sell', 'position_ref' => 'manual', 'ticket' => '9001'])]]);

        $this->assertNull($this->claim($follower));

        $this->assertSame('cancelled', TerminalCommand::sole()->status);
        $this->assertSame('max_symbol_exposure_exceeded', TerminalCommand::sole()->error_code);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public function test_terminal_reservations_are_exact_tenant_scoped_and_unknown_symbols_fail_closed(): void
    {
        [$owner, , $follower, $rule] = $this->terminalScenario();
        $commands = [];
        foreach ([['EURUSD', 'dispatched'], ['EURUSD', 'unknown'], ['EURUSD', 'queued'], ['eurusd', 'dispatched'], ['GBPUSD', 'dispatched']] as [$symbol, $status]) {
            $copy = TerminalCopy::factory()->create(['user_id' => $owner->id, 'copy_rule_id' => $rule->id, 'symbol' => $symbol]);
            $commands[] = TerminalCommand::factory()->create(['user_id' => $owner->id, 'terminal_link_id' => $follower->id,
                'terminal_copy_id' => $copy->id, 'status' => $status, 'requested_volume_micros' => 100000]);
        }
        TerminalCommand::factory()->create(['status' => 'dispatched']);
        $calculator = app(TerminalSymbolExposure::class);
        $link = $follower->fresh()->load('snapshot');
        $this->assertSame(200000, $calculator->occupied($link, 'EURUSD', 0, 1000000));
        $this->assertSame(300000, $calculator->occupied($link, 'EURUSD', 0, 1000000, [$commands[2]->id]));
        $this->assertSame(100000, $calculator->occupied($link, 'EURUSD', $commands[0]->terminal_copy_id, 1000000));
        $commands[1]->update(['payload' => ['symbol' => null]]);
        $this->assertGreaterThan(1000000, $calculator->occupied($link, 'EURUSD', 0, 1000000));
    }

    public function test_terminal_dispatch_rejects_an_invalid_limit_without_reserving_quota(): void
    {
        [$owner, , $follower] = $this->terminalScenario();
        $this->reconcile($owner);
        TradingAccount::whereKey($follower->trading_account_id)->update(['max_symbol_exposure_micros' => 0]);

        $this->assertNull($this->claim($follower));

        $this->assertSame('symbol_exposure_limit_invalid', TerminalCommand::sole()->error_code);
        $this->assertSame('cancelled', TerminalCommand::sole()->status);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public function test_terminal_partial_close_amend_and_close_ignore_a_lowered_invalid_symbol_limit(): void
    {
        [$owner, $master, $follower] = $this->terminalScenario();
        $follower->account->update(['max_symbol_exposure_micros' => 100000]);
        $this->reconcile($owner);
        $this->assertNotNull($this->claim($follower));
        $open = TerminalCommand::sole();
        $remote = $this->source(['ticket' => '9001', 'position_ref' => 'remote', 'magic' => $open->magic, 'comment' => 'DK:'.substr($open->command_id, 0, 24)]);
        $follower->snapshot->update(['positions' => [$remote]]);
        $this->reconcile($owner);
        $follower->account->update(['max_symbol_exposure_micros' => 0]);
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
        $this->assertSame('dispatched', TerminalCommand::where('kind', 'amend')->sole()->status);
        TerminalCommand::where('kind', 'amend')->update(['status' => 'filled']);
        $master->snapshot->update(['positions' => []]);
        $this->reconcile($owner);
        $this->assertNotNull($this->claim($follower));
        $this->assertDatabaseCount('billing_usages', 1);
    }

    public function test_ctrader_counts_manual_opposite_direction_volume_in_lots_and_ignores_other_symbol_ids(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        TradingAccount::whereKey($rule->follower_account_id)->update(['max_symbol_exposure_micros' => 150000]);
        $broker->positions['102']['8001'] = $this->brokerPosition('8001', side: 2);

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(0, $broker->opens);
        $this->assertSame('max_symbol_exposure_exceeded', AuditEntry::where('action', 'ctrader.copy_ignored')->sole()->context['reason']);
        $this->assertDatabaseCount('billing_usages', 0);
        $this->assertDatabaseCount('ctrader_commands', 0);
    }

    public function test_ctrader_distinguishes_broker_symbol_ids_and_plans_only_one_open_at_the_boundary(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        TradingAccount::whereKey($rule->follower_account_id)->update(['max_symbol_exposure_micros' => 100000]);
        CTraderSymbol::factory()->create(['trading_account_id' => $rule->follower_account_id, 'broker_symbol_id' => '2', 'name' => 'GBPUSD', 'lot_size' => 20000000]);
        $broker->positions['102']['8001'] = $this->brokerPosition('8001', symbol: 2);
        $broker->positions['101']['7002'] = $this->brokerPosition('7002', side: 2);
        $broker->positions['101']['7002']['tradeData']['openTimestamp'] = now()->subSecond()->getTimestampMs();

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->opens);
        $this->assertSame('max_symbol_exposure_exceeded', AuditEntry::where('action', 'ctrader.copy_ignored')->sole()->context['reason']);
        $this->assertDatabaseCount('billing_usages', 1);
    }

    public function test_ctrader_uses_the_fresh_symbol_limit_before_dispatch_and_never_reserves_when_it_is_invalid(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        $broker->afterSnapshot = fn () => TradingAccount::whereKey($rule->follower_account_id)->update(['max_symbol_exposure_micros' => 0]);

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(0, $broker->opens);
        $this->assertSame('symbol_exposure_limit_invalid', AuditEntry::where('action', 'ctrader.copy_ignored')->sole()->context['reason']);
        $this->assertDatabaseCount('billing_usages', 0);
        $this->assertDatabaseCount('ctrader_commands', 0);
    }

    #[DataProvider('fractionalNativeExposure')]
    public function test_ctrader_compares_exact_native_units_without_dropping_fractional_micro_lots(int $manualNative, int $expectedOpens): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        TradingAccount::whereKey($rule->follower_account_id)->update(['max_symbol_exposure_micros' => 100000]);
        CTraderSymbol::where('trading_account_id', $rule->follower_account_id)->update(['lot_size' => 3000000, 'min_volume' => 1, 'step_volume' => 1]);
        if ($manualNative > 0) {
            $broker->positions['102']['8001'] = $this->brokerPosition('8001', side: 2);
            $broker->positions['102']['8001']['tradeData']['volume'] = $manualNative;
        }

        $this->cycle($connection, $broker, $lease);

        $this->assertSame($expectedOpens, $broker->opens);
        $this->assertDatabaseCount('billing_usages', $expectedOpens);
        if ($expectedOpens === 0) {
            $this->assertSame('max_symbol_exposure_exceeded', AuditEntry::where('action', 'ctrader.copy_ignored')->sole()->context['reason']);
        } else {
            $this->assertSame(300000, CTraderCommand::sole()->requested_volume);
        }
    }

    public static function fractionalNativeExposure(): array
    {
        return [[0, 1], [1, 0]];
    }

    public function test_ctrader_partial_close_protection_and_close_remain_available_after_limit_is_invalid(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        TradingAccount::whereKey($rule->follower_account_id)->update(['max_symbol_exposure_micros' => 100000]);
        $this->cycle($connection, $broker, $lease);
        $this->assertSame(1, $broker->opens);
        TradingAccount::whereKey($rule->follower_account_id)->update(['max_symbol_exposure_micros' => 0]);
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

    private function paperScenario(): array
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $accounts = [];
        foreach (['master', 'follower'] as $name) {
            $accounts[] = TradingAccount::create(['user_id' => $owner->id, 'name' => $name, 'platform' => 'paper', 'broker' => 'Paper', 'login' => $name])->refresh();
        }
        $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $accounts[0]->id, 'follower_account_id' => $accounts[1]->id, 'symbols' => ['EURUSD']]);

        return [$owner, ...$accounts, $rule];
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

    private function terminalScenario(bool $aliases = false): array
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $master = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
        $follower = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
        $spec = ['min_lot_micros' => 10000, 'max_lot_micros' => 100000000, 'lot_step_micros' => 10000,
            'contract_size' => '100000', 'digits' => 5, 'base_currency' => 'EUR', 'quote_currency' => 'USD'];
        TerminalSnapshot::factory()->create(['terminal_link_id' => $master->id, 'positions' => [$this->source(['symbol' => $aliases ? 'EURUSD.m' : 'EURUSD'])], 'symbols' => [['name' => $aliases ? 'EURUSD.m' : 'EURUSD', ...$spec]]]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $follower->id, 'symbols' => [['name' => $aliases ? 'EURUSD.a' : 'EURUSD', ...$spec]]]);
        $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->trading_account_id, 'follower_account_id' => $follower->trading_account_id,
            'symbols' => ['EURUSD'], 'symbol_mappings' => $aliases ? ['EURUSD' => ['master' => 'EURUSD.m', 'follower' => 'EURUSD.a']] : null,
            'created_at' => now()->subSeconds(5)]);

        return [$owner, $master, $follower, $rule];
    }

    private function source(array $changes = []): array
    {
        return ['position_ref' => 'master-1', 'ticket' => '7001', 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000,
            'opened_at' => now()->subSecond()->getTimestampMs(), 'stop_loss' => '0', 'take_profit' => '0', 'magic' => 0, 'comment' => '', ...$changes];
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
        $broker = new SymbolExposureBrokerFake;
        $broker->positions['101']['7001'] = $this->brokerPosition('7001');
        $broker->positions['101']['7001']['tradeData']['openTimestamp'] = now()->subSecond()->getTimestampMs();
        $lease = (string) Str::uuid();
        $this->assertTrue(app(ConnectionLease::class)->acquire($connection->id, $lease));

        return [$connection, $broker, $lease, $rule];
    }

    private function brokerPosition(string $id, int $symbol = 1, int $side = 1): array
    {
        return ['positionId' => (int) $id, 'positionStatus' => 1, 'tradeData' => ['symbolId' => $symbol, 'tradeSide' => $side, 'volume' => 1000000]];
    }

    private function cycle(CTraderConnection $connection, SymbolExposureBrokerFake $broker, string $lease): void
    {
        app(DemoCopier::class)->cycle($connection, $broker, 'fake-token', $lease);
    }
}

class SymbolExposureBrokerFake implements DemoClientContract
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
            throw new RuntimeException('Unexpected symbol exposure test request: '.$type);
        }
        if ($position['positionStatus'] === 2) {
            unset($this->positions[$account][(string) $position['positionId']]);
        } else {
            $this->positions[$account][(string) $position['positionId']] = $position;
        }

        return ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'position' => $position, 'order' => ['orderId' => 8001]];
    }
}
