<?php

namespace Tests\Feature;

use App\Jobs\ProcessCopyExecution;
use App\Models\AuditEntry;
use App\Models\BillingUsagePeriod;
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
use App\Services\PaperExecutionRecovery;
use App\Trading\CTrader\ConnectionLease;
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\DemoCopier;
use App\Trading\PaperAdapter;
use App\Trading\Terminal\TerminalCoordinator;
use App\Trading\Terminal\TerminalDelivery;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class FixedVolumeSizingTest extends TestCase
{
    use RefreshDatabase;

    public function test_paper_fixed_lots_ignore_master_volume_and_multiplier_and_floor_to_the_follower_step(): void
    {
        [$owner, $master, $rule] = $this->paperScenario();
        $rule->update(['fixed_volume_micros' => 123456, 'multiplier_bps' => 90000]);
        $first = $this->paperExecution($owner, $master, 'fixed_first');
        $second = $this->paperExecution($owner, $master, 'fixed_second', volume: 300000);

        $this->process($first);
        $this->process($second);

        $this->assertSame(120000, $first->fresh()->volume_micros);
        $this->assertSame(120000, $second->fresh()->volume_micros);
        $this->assertSame(2, BillingUsagePeriod::sole()->consumed_count);
        $this->assertDatabaseCount('paper_positions', 2);
    }

    #[DataProvider('paperLimitCases')]
    public function test_paper_fixed_sizing_preserves_minimum_order_and_exposure_limits(int $fixed, int $orderLimit, int $exposureLimit, bool $existing, string $reason): void
    {
        [$owner, $master, $rule] = $this->paperScenario();
        $rule->update(['fixed_volume_micros' => 100000]);
        TradingAccount::whereKey($rule->follower_account_id)->update(['max_order_micros' => $orderLimit, 'max_exposure_micros' => $exposureLimit]);
        if ($existing) {
            $this->process($this->paperExecution($owner, $master, 'existing'));
        }
        $rule->update(['fixed_volume_micros' => $fixed]);
        $execution = $this->paperExecution($owner, $master, 'limited');

        $this->process($execution);

        $this->assertSame('rejected', $execution->fresh()->status);
        $this->assertSame($reason, $execution->fresh()->reason);
        $this->assertDatabaseCount('billing_usages', $existing ? 1 : 0);
        $this->assertDatabaseCount('paper_positions', $existing ? 1 : 0);
    }

    public static function paperLimitCases(): array
    {
        return ['minimum' => [1, 1000000, 5000000, false, 'below_minimum_volume'],
            'order' => [200000, 100000, 5000000, false, 'max_order_exceeded'],
            'exposure' => [100000, 100000, 150000, true, 'max_exposure_exceeded']];
    }

    public function test_paper_recovery_uses_current_fixed_sizing_and_close_uses_the_original_opened_volume(): void
    {
        [$owner, $master, $rule] = $this->paperScenario();
        $open = $this->paperExecution($owner, $master, 'recovered');
        (new ProcessCopyExecution($open->id))->failed(null);
        $rule->update(['fixed_volume_micros' => 150000]);
        app(PaperExecutionRecovery::class)->retry($owner->id, $open->id, 1);

        (new ProcessCopyExecution($open->id, 2))->handle(app(PaperAdapter::class));
        $rule->update(['fixed_volume_micros' => 0, 'multiplier_bps' => 0]);
        $close = $this->paperExecution($owner, $master, 'recovered', 'close');
        $this->process($close);

        $this->assertSame(150000, $open->fresh()->volume_micros);
        $this->assertSame(150000, $close->fresh()->volume_micros);
        $this->assertSame('closed', PaperPosition::sole()->status);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_invalid_persisted_fixed_configuration_fails_closed_in_paper_without_quota(): void
    {
        [$owner, $master, $rule] = $this->paperScenario();
        $rule->update(['fixed_volume_micros' => 100000001]);
        $execution = $this->paperExecution($owner, $master, 'invalid');

        $this->process($execution);

        $this->assertSame('invalid_sizing_configuration', $execution->fresh()->reason);
        $this->assertDatabaseCount('paper_positions', 0);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public function test_terminal_fixed_lots_are_rounded_and_claimed_without_changing_the_ea_wire_format(): void
    {
        [$owner, , $follower, $rule] = $this->terminalScenario();
        $rule->update(['fixed_volume_micros' => 234567]);
        $follower->snapshot->update(['symbols' => [$this->terminalSpec(['lot_step_micros' => 25000])]]);

        $this->reconcile($owner);
        $wire = $this->claim($follower);

        $this->assertSame(225000, TerminalCommand::sole()->requested_volume_micros);
        $this->assertSame('225000', explode('|', $wire)[5]);
        $this->assertCount(12, explode('|', $wire));
        $this->assertSameJsonObject(['fixed_volume_micros' => 234567, 'multiplier_bps' => null], TerminalCommand::sole()->payload['sizing']);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
    }

    #[DataProvider('terminalSizingChanges')]
    public function test_terminal_claim_rejects_changed_or_invalid_sizing_before_quota(?int $fixed, string $reason): void
    {
        [$owner, , $follower, $rule] = $this->terminalScenario();
        $rule->update(['fixed_volume_micros' => 150001]);
        $this->reconcile($owner);
        $rule->update(['fixed_volume_micros' => $fixed]);

        $this->assertNull($this->claim($follower));

        $this->assertSame('cancelled', TerminalCommand::sole()->status);
        $this->assertSame($reason, TerminalCommand::sole()->error_code);
        $this->assertSame('ignored', TerminalCopy::sole()->status);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public static function terminalSizingChanges(): array
    {
        return ['fixed_changed_inside_same_step' => [150002, 'configuration_changed'],
            'back_to_multiplier' => [null, 'configuration_changed'], 'invalid_zero' => [0, 'invalid_sizing_configuration']];
    }

    #[DataProvider('terminalMetadataVersions')]
    public function test_terminal_fixed_mode_ignores_unused_multiplier_edits_for_new_and_legacy_commands(bool $legacy): void
    {
        [$owner, , $follower, $rule] = $this->terminalScenario();
        $rule->update(['fixed_volume_micros' => 150000]);
        $this->reconcile($owner);
        $command = TerminalCommand::sole();
        if ($legacy) {
            $payload = $command->payload;
            unset($payload['sizing']);
            $command->update(['payload' => $payload]);
        }
        $rule->update(['multiplier_bps' => 90000]);

        $this->assertStringContainsString('|150000|', $this->claim($follower));

        $this->assertSame('dispatched', $command->fresh()->status);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
    }

    public static function terminalMetadataVersions(): array
    {
        return ['new_sizing_snapshot' => [false], 'legacy_volume_only' => [true]];
    }

    public function test_terminal_payload_key_order_does_not_replace_an_identical_queued_command_or_block_its_claim(): void
    {
        [$owner, , $follower, $rule] = $this->terminalScenario();
        $rule->update(['fixed_volume_micros' => 150000]);
        $this->reconcile($owner);
        $command = TerminalCommand::sole();
        $payload = array_reverse($command->payload, true);
        $payload['sizing'] = array_reverse($payload['sizing'], true);
        $command->update(['payload' => $payload]);

        $this->reconcile($owner);

        $this->assertSame($command->id, TerminalCommand::sole()->id);
        $this->assertSame('queued', $command->fresh()->status);
        $this->assertStringContainsString('|150000|', $this->claim($follower));
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
    }

    #[DataProvider('terminalPlanningLimits')]
    public function test_terminal_planning_rejects_invalid_or_untradeable_fixed_lots_without_commands_or_quota(int $fixed, string $reason): void
    {
        [$owner, , , $rule] = $this->terminalScenario();
        $rule->update(['fixed_volume_micros' => $fixed]);

        $this->reconcile($owner);

        $this->assertSame('ignored', TerminalCopy::sole()->status);
        $this->assertSame($reason, AuditEntry::sole()->context['reason']);
        $this->assertDatabaseCount('terminal_commands', 0);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public static function terminalPlanningLimits(): array
    {
        return ['minimum' => [1, 'volume_limit'], 'order_limit' => [2000000, 'volume_limit'], 'invalid' => [0, 'invalid_sizing_configuration']];
    }

    #[DataProvider('terminalLimitChanges')]
    public function test_terminal_claim_rechecks_current_account_limits_without_reserving_quota(bool $manualPosition, string $reason): void
    {
        [$owner, , $follower, $rule] = $this->terminalScenario();
        $rule->update(['fixed_volume_micros' => 150000]);
        $this->reconcile($owner);
        if ($manualPosition) {
            $follower->account->update(['max_order_micros' => 150000, 'max_exposure_micros' => 200000]);
            $follower->snapshot->update(['positions' => [$this->terminalSource(['position_ref' => 'manual', 'ticket' => '9999'])]]);
        } else {
            $follower->account->update(['max_order_micros' => 100000]);
        }

        $this->assertNull($this->claim($follower));

        $this->assertSame($reason, TerminalCommand::sole()->error_code);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public static function terminalLimitChanges(): array
    {
        return ['order_limit_reduced' => [false, 'volume_limit'], 'manual_position_added' => [true, 'max_exposure_exceeded']];
    }

    public function test_terminal_partial_and_full_closes_keep_the_initial_fixed_volume_after_configuration_changes(): void
    {
        [$owner, $master, $follower, $rule] = $this->terminalScenario();
        $rule->update(['fixed_volume_micros' => 200000]);
        $this->reconcile($owner);
        $this->claim($follower);
        $opening = TerminalCommand::sole();
        $position = $this->terminalSource(['position_ref' => 'follower-1', 'ticket' => '9001', 'volume_micros' => 200000,
            'magic' => $opening->magic, 'comment' => 'DK:'.substr($opening->command_id, 0, 24)]);
        $follower->snapshot->update(['positions' => [$position]]);
        $this->reconcile($owner);
        $rule->update(['fixed_volume_micros' => 0]);
        $master->snapshot->update(['positions' => [$this->terminalSource(['stop_loss' => '1.05000'])]]);
        $this->reconcile($owner);
        $this->assertStringContainsString('|amend|', $this->claim($follower));
        $position['stop_loss'] = '1.05000';
        $follower->snapshot->update(['positions' => [$position]]);
        $this->reconcile($owner);
        $master->snapshot->update(['positions' => [$this->terminalSource(['volume_micros' => 50000, 'stop_loss' => '1.05000'])]]);
        $this->reconcile($owner);
        $this->assertSame('100000', explode('|', $this->claim($follower))[5]);
        $position['volume_micros'] = 100000;
        $follower->snapshot->update(['positions' => [$position]]);
        $this->reconcile($owner);
        $master->snapshot->update(['positions' => []]);
        $this->reconcile($owner);
        $this->assertSame('100000', explode('|', $this->claim($follower))[5]);
        $follower->snapshot->update(['positions' => []]);
        $this->reconcile($owner);

        $this->assertSame('closed', TerminalCopy::sole()->status);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_ctrader_fixed_lots_use_the_target_lot_size_and_integer_step_with_different_broker_lots(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        $rule->update(['fixed_volume_micros' => 234567]);
        CTraderSymbol::where('trading_account_id', $rule->follower_account_id)->update(['lot_size' => 100000000]);

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(23400000, CTraderCommand::where('kind', 'open')->sole()->requested_volume);
        $this->assertSame(23400000, CTraderCopy::sole()->follower_initial_volume);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame(1, $broker->opens);
    }

    #[DataProvider('ctraderSizingRejections')]
    public function test_ctrader_fixed_sizing_preserves_broker_order_exposure_and_config_guards(int $fixed, int $orderLimit, int $exposureLimit, bool $manual, string $reason): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        $rule->update(['fixed_volume_micros' => $fixed]);
        TradingAccount::whereKey($rule->follower_account_id)->update(['max_order_micros' => $orderLimit, 'max_exposure_micros' => $exposureLimit]);
        if ($manual) {
            $broker->positions['102']['9999'] = ['positionId' => 9999, 'positionStatus' => 1, 'tradeData' => ['symbolId' => 1, 'tradeSide' => 1, 'volume' => 1000000]];
        }

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(0, $broker->opens);
        $this->assertSame($reason, AuditEntry::sole()->context['reason']);
        $this->assertDatabaseCount('billing_usages', 0);
        $this->assertDatabaseCount('ctrader_commands', 0);
    }

    public static function ctraderSizingRejections(): array
    {
        return ['below_minimum' => [1, 1000000, 5000000, false, 'broker_volume_limit'],
            'order_limit' => [200000, 100000, 5000000, false, 'max_order_exceeded'],
            'exposure_limit' => [100000, 100000, 150000, true, 'max_exposure_exceeded'],
            'invalid_fixed' => [0, 1000000, 5000000, false, 'invalid_sizing_configuration']];
    }

    public function test_ctrader_checks_fixed_configuration_again_before_sending_even_when_rounding_is_unchanged(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        $rule->update(['fixed_volume_micros' => 150001]);
        $event = 'eloquent.updated: '.CTraderCopy::class;
        Event::listen($event, function (CTraderCopy $copy) use ($rule): void {
            if ($copy->source_broker_symbol_id !== null) {
                $rule->update(['fixed_volume_micros' => 150002]);
            }
        });
        try {
            $this->cycle($connection, $broker, $lease);
        } finally {
            Event::forget($event);
        }

        $this->assertSame(0, $broker->opens);
        $this->assertSame('configuration_changed', AuditEntry::sole()->context['reason']);
        $this->assertDatabaseCount('ctrader_commands', 0);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public function test_ctrader_fixed_lot_conversion_does_not_overflow_before_broker_volume_limits_are_applied(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        $rule->update(['fixed_volume_micros' => 100000000]);
        CTraderSymbol::where('trading_account_id', $rule->follower_account_id)->update(['lot_size' => PHP_INT_MAX]);

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(0, $broker->opens);
        $this->assertSame('broker_volume_limit', AuditEntry::sole()->context['reason']);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public function test_ctrader_fixed_mode_ignores_an_unused_multiplier_change_before_dispatch(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        $rule->update(['fixed_volume_micros' => 150000]);
        $event = 'eloquent.updated: '.CTraderCopy::class;
        Event::listen($event, function (CTraderCopy $copy) use ($rule): void {
            if ($copy->source_broker_symbol_id !== null) {
                $rule->update(['multiplier_bps' => 90000]);
            }
        });
        try {
            $this->cycle($connection, $broker, $lease);
        } finally {
            Event::forget($event);
        }

        $this->assertSame(1, $broker->opens);
        $this->assertSame(1500000, CTraderCommand::where('kind', 'open')->sole()->requested_volume);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_a_ctrader_open_already_sent_keeps_its_requested_fixed_volume_after_configuration_changes(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        $rule->update(['fixed_volume_micros' => 200000]);
        $broker->afterSend = fn () => $rule->update(['fixed_volume_micros' => 100000]);

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(2000000, CTraderCommand::where('kind', 'open')->sole()->requested_volume);
        $this->assertSame(2000000, CTraderCopy::sole()->follower_initial_volume);
        $this->assertSame('filled', CTraderCommand::where('kind', 'open')->sole()->status);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_ctrader_partial_closes_and_protections_ignore_later_invalid_fixed_sizing(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        $rule->update(['fixed_volume_micros' => 200000]);
        $this->cycle($connection, $broker, $lease);
        $rule->update(['fixed_volume_micros' => 0, 'multiplier_bps' => 0]);
        $broker->positions['101']['7001']['stopLoss'] = 1.05;
        $broker->positions['101']['7001']['takeProfit'] = 1.15;
        $this->cycle($connection, $broker, $lease);
        $broker->positions['101']['7001']['tradeData']['volume'] = 500000;
        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1000000, CTraderCopy::sole()->follower_volume);
        $this->assertSame(1000000, CTraderCommand::where('kind', 'close')->sole()->requested_volume);
        unset($broker->positions['101']['7001']);
        $this->cycle($connection, $broker, $lease);

        $this->assertSame('closed', CTraderCopy::sole()->status);
        $this->assertSame(1, $broker->amends);
        $this->assertSame(2, $broker->closes);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_fixed_volume_migration_refuses_to_drop_active_sizing_configuration(): void
    {
        [, , $rule] = $this->paperScenario();
        $rule->update(['fixed_volume_micros' => 100000]);
        $migration = require database_path('migrations/2026_12_05_232401_add_fixed_volume_to_copy_rules.php');

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    /** @return array{User, TradingAccount, CopyRule} */
    private function paperScenario(): array
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $master = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Master', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'master']);
        $follower = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Follower', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'follower']);
        $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->id, 'follower_account_id' => $follower->id,
            'symbols' => ['EURUSD'], 'multiplier_bps' => 5000]);

        return [$owner, $master, $rule];
    }

    private function paperExecution(User $owner, TradingAccount $master, string $reference, string $kind = 'open', int $volume = 100000): CopyExecution
    {
        [$event] = app(EventIngestor::class)->ingest($owner->id, ['event_id' => (string) Str::uuid(), 'master_account_id' => $master->id,
            'position_ref' => $reference, 'kind' => $kind, 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => $volume]);

        return CopyExecution::where('trade_event_id', $event->id)->sole();
    }

    private function process(CopyExecution $execution): void
    {
        (new ProcessCopyExecution($execution->id))->handle(app(PaperAdapter::class));
    }

    /** @return array{User, TerminalLink, TerminalLink, CopyRule} */
    private function terminalScenario(): array
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $master = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
        $follower = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $master->id, 'positions' => [$this->terminalSource()]]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $follower->id]);
        $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->trading_account_id, 'follower_account_id' => $follower->trading_account_id,
            'symbols' => ['EURUSD'], 'multiplier_bps' => 5000, 'created_at' => now()->subSeconds(5)]);

        return [$owner, $master, $follower, $rule];
    }

    private function terminalSpec(array $changes = []): array
    {
        return [...['name' => 'EURUSD', 'min_lot_micros' => 10000, 'max_lot_micros' => 100000000, 'lot_step_micros' => 10000,
            'contract_size' => '100000', 'digits' => 5], ...$changes];
    }

    private function terminalSource(array $changes = []): array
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

    /** @return array{CTraderConnection, FixedSizingBrokerFake, string, CopyRule} */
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
            'symbols' => ['EURUSD'], 'multiplier_bps' => 5000, 'created_at' => now()->subSeconds(5)]);
        $broker = new FixedSizingBrokerFake;
        $broker->positions['101']['7001'] = ['positionId' => 7001, 'positionStatus' => 1,
            'tradeData' => ['symbolId' => 1, 'tradeSide' => 1, 'volume' => 1000000, 'openTimestamp' => now()->subSecond()->getTimestampMs()]];
        $lease = (string) Str::uuid();
        $this->assertTrue(app(ConnectionLease::class)->acquire($connection->id, $lease));

        return [$connection, $broker, $lease, $rule];
    }

    private function cycle(CTraderConnection $connection, FixedSizingBrokerFake $broker, string $lease): void
    {
        app(DemoCopier::class)->cycle($connection, $broker, 'fake-token', $lease);
    }
}

class FixedSizingBrokerFake implements DemoClientContract
{
    public array $positions = ['101' => [], '102' => []];

    public int $opens = 0;

    public int $amends = 0;

    public int $closes = 0;

    public ?Closure $afterSend = null;

    public function connect(): void {}

    public function close(): void {}

    public function drain(): void {}

    public function waitForEvents(float $timeoutSeconds): array
    {
        return [];
    }

    public function request(int $type, array $payload, int $expectedType, ?string $messageId = null): array
    {
        $accountId = (string) $payload['ctidTraderAccountId'];
        if ($type === 2102) {
            return ['ctidTraderAccountId' => $payload['ctidTraderAccountId']];
        }
        if ($type === 2124) {
            return ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'position' => array_values($this->positions[$accountId]), 'order' => []];
        }
        if ($type === 2106) {
            $this->opens++;
            $position = ['positionId' => 9001, 'positionStatus' => 1, 'tradeData' => ['symbolId' => $payload['symbolId'], 'tradeSide' => $payload['tradeSide'],
                'volume' => $payload['volume'], 'label' => $payload['label']]];
        } elseif ($type === 2110) {
            $this->amends++;
            $position = [...$this->positions[$accountId][(string) $payload['positionId']], 'stopLoss' => $payload['stopLoss'], 'takeProfit' => $payload['takeProfit']];
        } elseif ($type === 2111) {
            $this->closes++;
            $position = $this->positions[$accountId][(string) $payload['positionId']];
            $position['tradeData']['volume'] -= $payload['volume'];
            $position['positionStatus'] = $position['tradeData']['volume'] === 0 ? 2 : 1;
        } else {
            throw new RuntimeException('Unexpected fixed sizing test request: '.$type);
        }
        if ($position['positionStatus'] === 2) {
            unset($this->positions[$accountId][(string) $position['positionId']]);
        } else {
            $this->positions[$accountId][(string) $position['positionId']] = $position;
        }
        $callback = $this->afterSend;
        $this->afterSend = null;
        $callback?->__invoke();

        return ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'position' => $position, 'order' => ['orderId' => 8001]];
    }
}
