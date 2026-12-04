<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\BillingUsagePeriod;
use App\Models\CopyRule;
use App\Models\CTraderCommand;
use App\Models\CTraderConnection;
use App\Models\CTraderCopy;
use App\Models\CTraderSymbol;
use App\Models\TradingAccount;
use App\Trading\CTrader\AmbiguousResult;
use App\Trading\CTrader\ConnectionLease;
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\DemoCopier;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CTraderSymbolMappingTest extends TestCase
{
    use RefreshDatabase;

    public function test_alias_copy_freezes_broker_identity_through_protection_partial_and_full_close(): void
    {
        [$connection, , $follower, $rule, $broker, $lease] = $this->scenario();
        $broker->positions['101']['7001']['stopLoss'] = 1.05;
        $broker->positions['101']['7001']['takeProfit'] = 1.15;

        $this->cycle($connection, $broker, $lease);

        $copy = CTraderCopy::sole();
        $this->assertSame('EURUSD.m', $copy->symbol);
        $this->assertSame('EURUSD.a', $copy->target_symbol);
        $this->assertSame('10', $copy->source_broker_symbol_id);
        $this->assertSame('20', $copy->target_broker_symbol_id);
        $this->assertSame(1, $copy->source_side);
        $this->assertSame(20, CTraderCommand::where('kind', 'open')->sole()->payload['symbolId']);
        $this->assertSame(1.05, $broker->positions['102']['9001']['stopLoss']);

        $rule->update(['symbol_mappings' => ['EURUSD' => ['master' => 'EURUSD.m', 'follower' => 'EURUSD.other']]]);
        CTraderSymbol::where('trading_account_id', $follower->id)->update(['name' => 'EURUSD.renamed']);
        $broker->positions['101']['7001']['tradeData']['volume'] = 500000;
        $broker->positions['101']['7001']['stopLoss'] = 1.06;

        $this->cycle($connection, $broker, $lease);
        $this->cycle($connection, $broker, $lease);

        $this->assertSame(200000, $broker->positions['102']['9001']['tradeData']['volume']);
        $this->assertSame(1.06, $broker->positions['102']['9001']['stopLoss']);
        $this->assertDatabaseHas('ctrader_commands', ['kind' => 'close', 'requested_volume' => 300000, 'status' => 'filled']);

        $broker->positions['101'] = [];
        $this->cycle($connection, $broker, $lease);

        $this->assertSame([], $broker->positions['102']);
        $this->assertSame(1, $broker->opens);
        $this->assertSame(2, $broker->closes);
        $this->assertSame('closed', $copy->fresh()->status);
        $this->assertSame('EURUSD.a', $copy->fresh()->target_symbol);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_unknown_alias_open_recovers_from_unique_identity_after_metadata_rename(): void
    {
        [$connection, , $follower, , $broker, $lease] = $this->scenario();
        $this->loseOpeningReply($connection, $broker, $lease);
        CTraderSymbol::where('trading_account_id', $follower->id)->update(['name' => 'EURUSD.renamed']);

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->opens);
        $this->assertSame('filled', CTraderCommand::sole()->status);
        $this->assertSame('9001', CTraderCopy::sole()->follower_position_id);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
    }

    #[DataProvider('ambiguousSnapshotEvidence')]
    public function test_unknown_open_rejects_conflicting_or_duplicated_broker_evidence(string $evidence): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        $this->loseOpeningReply($connection, $broker, $lease);
        if ($evidence === 'duplicate_label') {
            $broker->positions['102']['9002'] = [...$broker->positions['102']['9001'], 'positionId' => 9002];
        } else {
            $broker->positions['102']['9001']['tradeData'][$evidence] = $evidence === 'symbolId' ? 21 : 2;
        }

        $this->cycle($connection, $broker, $lease);
        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->opens);
        $this->assertSame('unknown', CTraderCommand::sole()->status);
        $this->assertSame('position_identity_mismatch', CTraderCommand::sole()->error_code);
        $this->assertSame('needs_review', CTraderCopy::sole()->status);
        $this->assertNull(CTraderCopy::sole()->follower_position_id);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame(1, AuditEntry::where('action', 'ctrader.position_identity_mismatch')->count());
    }

    public static function ambiguousSnapshotEvidence(): array
    {
        return [['symbolId'], ['tradeSide'], ['duplicate_label']];
    }

    #[DataProvider('incorrectExecutionIdentity')]
    public function test_incorrect_execution_response_keeps_quota_reserved_until_authoritative_reconciliation(string $field): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        $broker->replyMutation = static function (array $reply) use ($field): array {
            if ($field === 'account') {
                $reply['ctidTraderAccountId'] = 999;
            } else {
                $reply['position']['tradeData'][$field] = match ($field) {
                    'symbolId' => 21, 'tradeSide' => 2, 'label' => 'another-order',
                };
            }

            return $reply;
        };

        try {
            $this->cycle($connection, $broker, $lease);
            $this->fail('An unproven execution must stay uncertain.');
        } catch (AmbiguousResult) {
            $this->assertSame('needs_review', CTraderCopy::sole()->status);
            $this->assertSame('unknown', CTraderCommand::sole()->status);
            $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
            $this->assertSame(0, BillingUsagePeriod::sole()->consumed_count);
        }

        $broker->replyMutation = null;
        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->opens);
        $this->assertSame('filled', CTraderCommand::sole()->status);
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public static function incorrectExecutionIdentity(): array
    {
        return [['symbolId'], ['tradeSide'], ['label'], ['account']];
    }

    #[DataProvider('changedPositionIdentity')]
    public function test_changed_source_or_follower_identity_cannot_close_or_amend_another_instrument(string $accountId, string $field): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        $this->cycle($connection, $broker, $lease);
        $broker->positions['101']['7001']['tradeData']['volume'] = 500000;
        $broker->positions['101']['7001']['stopLoss'] = 1.06;
        $positionId = $accountId === '101' ? '7001' : '9001';
        $broker->positions[$accountId][$positionId]['tradeData'][$field] = $field === 'symbolId' ? 99 : 2;

        $this->cycle($connection, $broker, $lease);

        $this->assertSame('needs_review', CTraderCopy::sole()->status);
        $this->assertSame(0, $broker->closes);
        $this->assertSame(0, $broker->amends);
        $this->assertSame(1, $broker->opens);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public static function changedPositionIdentity(): array
    {
        return [['101', 'symbolId'], ['101', 'tradeSide'], ['102', 'symbolId'], ['102', 'tradeSide']];
    }

    #[DataProvider('configurationRaces')]
    public function test_mapping_and_metadata_are_rechecked_before_any_quota_reservation(string $race): void
    {
        [$connection, , $follower, $rule, $broker, $lease] = $this->scenario();
        $event = 'eloquent.created: '.CTraderCopy::class;
        Event::listen($event, static function () use ($race, $rule, $follower): void {
            if ($race === 'mapping') {
                CopyRule::whereKey($rule->id)->update(['symbol_mappings' => ['EURUSD' => ['master' => 'EURUSD.m', 'follower' => 'EURUSD.other']]]);
            } elseif ($race === 'target_id') {
                CTraderSymbol::where('trading_account_id', $follower->id)->update(['broker_symbol_id' => '21']);
            } elseif ($race === 'target_name') {
                CTraderSymbol::where('trading_account_id', $follower->id)->update(['name' => 'EURUSD.other']);
            } else {
                CTraderSymbol::where('trading_account_id', $follower->id)->update(['digits' => 3]);
            }
        });
        try {
            $this->cycle($connection, $broker, $lease);
        } finally {
            Event::forget($event);
        }

        $this->assertSame(0, $broker->opens);
        $this->assertSame('ignored', CTraderCopy::sole()->status);
        $this->assertDatabaseCount('ctrader_commands', 0);
        $this->assertDatabaseCount('billing_usage_periods', 0);
        $this->assertContains(AuditEntry::where('action', 'ctrader.copy_ignored')->sole()->context['reason'], ['configuration_changed', 'symbol_specification_mismatch']);
    }

    public static function configurationRaces(): array
    {
        return [['mapping'], ['target_id'], ['target_name'], ['digits']];
    }

    #[DataProvider('volumeSpecificationRaces')]
    public function test_canonical_lot_size_and_volume_limits_are_recalculated_before_quota_reservation(string $account, string $field, int $value): void
    {
        [$connection, $master, $follower, $rule, $broker, $lease] = $this->scenario();
        CTraderSymbol::whereIn('trading_account_id', [$master->id, $follower->id])->update(['name' => 'EURUSD']);
        $rule->update(['symbol_mappings' => null]);
        $accountId = $account === 'master' ? $master->id : $follower->id;
        $event = 'eloquent.created: '.CTraderCopy::class;
        Event::listen($event, static function () use ($accountId, $field, $value): void {
            CTraderSymbol::where('trading_account_id', $accountId)->update([$field => $value]);
        });
        try {
            $this->cycle($connection, $broker, $lease);
        } finally {
            Event::forget($event);
        }

        $this->assertSame(0, $broker->opens);
        $this->assertSame('ignored', CTraderCopy::sole()->status);
        $this->assertDatabaseCount('ctrader_commands', 0);
        $this->assertDatabaseCount('billing_usage_periods', 0);
        $this->assertSame('configuration_changed', AuditEntry::where('action', 'ctrader.copy_ignored')->sole()->context['reason']);
    }

    public static function volumeSpecificationRaces(): array
    {
        return [
            ['master', 'lot_size', 20000000],
            ['follower', 'lot_size', 20000000],
            ['follower', 'step_volume', 300000],
            ['follower', 'min_volume', 600000],
            ['follower', 'max_volume', 400000],
            ['follower', 'step_volume', 0],
        ];
    }

    public function test_canonical_symbols_preserve_broker_lot_size_conversion_with_current_metadata(): void
    {
        [$connection, $master, $follower, $rule, $broker, $lease] = $this->scenario();
        CTraderSymbol::whereIn('trading_account_id', [$master->id, $follower->id])->update(['name' => 'EURUSD']);
        CTraderSymbol::where('trading_account_id', $follower->id)->update(['lot_size' => 20000000]);
        $rule->update(['symbol_mappings' => null]);

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->opens);
        $this->assertSame(1000000, $broker->positions['102']['9001']['tradeData']['volume']);
        $this->assertSame(1000000, CTraderCommand::sole()->requested_volume);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
    }

    public function test_alias_without_matching_currency_metadata_is_rejected_without_using_quota(): void
    {
        [$connection, , $follower, , $broker, $lease] = $this->scenario();
        CTraderSymbol::where('trading_account_id', $follower->id)->update(['quote_currency' => 'JPY']);

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(0, $broker->opens);
        $this->assertDatabaseCount('ctrader_commands', 0);
        $this->assertDatabaseCount('billing_usage_periods', 0);
        $this->assertSame('symbol_specification_mismatch', AuditEntry::where('action', 'ctrader.copy_ignored')->sole()->context['reason']);
    }

    public function test_legacy_copy_uses_original_open_payload_and_requires_source_identity_proof(): void
    {
        [$connection, $master, $follower, $rule, $broker, $lease] = $this->scenario();
        CTraderSymbol::whereIn('trading_account_id', [$master->id, $follower->id])->update(['name' => 'EURUSD']);
        $rule->update(['symbol_mappings' => null]);
        $this->cycle($connection, $broker, $lease);
        $copy = CTraderCopy::sole();
        $copy->update(['target_symbol' => null, 'target_broker_symbol_id' => null, 'source_broker_symbol_id' => null, 'source_side' => null]);
        CTraderSymbol::where('trading_account_id', $follower->id)->update(['name' => 'EURUSD.renamed']);
        $broker->positions['101']['7001']['tradeData']['volume'] = 500000;

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->closes);
        $this->assertSame(200000, $broker->positions['102']['9001']['tradeData']['volume']);
        $this->assertSame('open', $copy->fresh()->status);

        CTraderSymbol::where('trading_account_id', $master->id)->update(['name' => 'EURUSD.other']);
        $broker->positions['101']['7001']['stopLoss'] = 1.05;
        $this->cycle($connection, $broker, $lease);

        $this->assertSame('needs_review', $copy->fresh()->status);
        $this->assertSame(1, $broker->closes);
        $this->assertSame(0, $broker->amends);

        $broker->positions['101'] = [];
        $this->cycle($connection, $broker, $lease);
        $this->assertSame('closed', $copy->fresh()->status);
        $this->assertSame(2, $broker->closes);
    }

    public function test_legacy_copy_without_original_open_evidence_does_not_infer_target_from_current_mapping(): void
    {
        [$connection, , , $rule, $broker, $lease] = $this->scenario();
        CTraderCopy::factory()->create([
            'user_id' => $connection->user_id, 'copy_rule_id' => $rule->id, 'master_position_id' => '7001',
            'symbol' => 'EURUSD.m', 'follower_position_id' => '9001', 'status' => 'open',
            'follower_initial_volume' => 500000, 'follower_volume' => 500000,
        ]);
        $broker->positions['102']['9001'] = ['positionId' => 9001, 'tradeData' => ['symbolId' => 20, 'tradeSide' => 1, 'volume' => 500000]];
        $broker->positions['101'] = [];

        $this->cycle($connection, $broker, $lease);

        $this->assertSame('needs_review', CTraderCopy::sole()->status);
        $this->assertSame(0, $broker->closes);
        $this->assertSame(0, $broker->amends);
        $this->assertSame(0, $broker->opens);
        $this->assertDatabaseCount('ctrader_commands', 0);
    }

    public function test_legacy_source_identity_requires_exact_name_case_independently_of_database_collation(): void
    {
        [$connection, $master, , , $broker, $lease] = $this->scenario();
        $this->cycle($connection, $broker, $lease);
        CTraderCopy::sole()->update(['target_symbol' => null, 'target_broker_symbol_id' => null, 'source_broker_symbol_id' => null, 'source_side' => null]);
        CTraderSymbol::where('trading_account_id', $master->id)->update(['name' => 'eurusd.m']);
        $broker->positions['101']['7001']['tradeData']['volume'] = 500000;
        $broker->positions['101']['7001']['stopLoss'] = 1.05;

        $this->cycle($connection, $broker, $lease);

        $this->assertSame('needs_review', CTraderCopy::sole()->status);
        $this->assertSame(0, $broker->closes);
        $this->assertSame(0, $broker->amends);
        $this->assertSame(1, $broker->opens);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    #[DataProvider('nonOpeningKinds')]
    public function test_uncertain_close_or_amend_preserves_position_binding_and_rejects_wrong_snapshot_identity(string $kind): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        $this->cycle($connection, $broker, $lease);
        if ($kind === 'close') {
            $broker->positions['101']['7001']['tradeData']['volume'] = 500000;
        } else {
            $broker->positions['101']['7001']['stopLoss'] = 1.05;
        }
        $broker->replyMutation = static function (array $reply): array {
            $reply['position']['positionId'] = 9002;

            return $reply;
        };
        try {
            $this->cycle($connection, $broker, $lease);
            $this->fail('A response for another position cannot complete the command.');
        } catch (AmbiguousResult) {
            $this->assertSame('9001', CTraderCopy::sole()->follower_position_id);
        }
        $broker->replyMutation = null;
        $broker->positions['102']['9001']['tradeData']['tradeSide'] = 2;

        $this->cycle($connection, $broker, $lease);

        $command = CTraderCommand::where('kind', $kind)->sole();
        $this->assertSame('unknown', $command->status);
        $this->assertSame('position_identity_mismatch', $command->error_code);
        $this->assertSame('needs_review', CTraderCopy::sole()->status);
        $this->assertSame('9001', CTraderCopy::sole()->follower_position_id);
        $this->assertSame($kind === 'close' ? 1 : 0, $broker->closes);
        $this->assertSame($kind === 'amend' ? 1 : 0, $broker->amends);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public static function nonOpeningKinds(): array
    {
        return [['close'], ['amend']];
    }

    #[DataProvider('historicalOrderEvidence')]
    public function test_closed_unknown_open_requires_matching_historical_symbol_and_side(string $evidence, bool $valid): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        $this->loseOpeningReply($connection, $broker, $lease);
        $broker->positions['102'] = [];
        $command = CTraderCommand::sole();
        $order = ['clientOrderId' => $command->command_id, 'orderId' => 77, 'positionId' => 9001,
            'orderStatus' => 2, 'executedVolume' => 500000, 'tradeData' => ['symbolId' => 20, 'tradeSide' => 1]];
        if ($evidence === 'positionId') {
            $command->update(['broker_position_id' => '9001']);
            $order['positionId'] = 9002;
        } elseif (! $valid && $evidence !== 'duplicate') {
            $order['tradeData'][$evidence] = $evidence === 'symbolId' ? 21 : 2;
        }
        $broker->orderHistory = $evidence === 'duplicate' ? [$order, [...$order, 'orderId' => 78]] : [$order];

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->opens);
        $this->assertSame($valid ? 'filled' : 'unknown', $command->fresh()->status);
        $this->assertSame($valid ? 'closed' : 'needs_review', CTraderCopy::sole()->status);
        $this->assertSame($valid ? 1 : 0, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame($valid ? 0 : 1, BillingUsagePeriod::sole()->reserved_count);
        if ($evidence === 'positionId') {
            $this->assertSame('9001', $command->fresh()->broker_position_id);
        }
    }

    #[DataProvider('historicalOrderEvidence')]
    public function test_terminal_partial_fill_requires_matching_order_and_position_identity(string $evidence, bool $valid): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        $this->loseOpeningReply($connection, $broker, $lease);
        $broker->positions['102']['9001']['tradeData']['volume'] = 200000;
        $command = CTraderCommand::sole();
        $order = ['clientOrderId' => $command->command_id, 'orderId' => 77, 'positionId' => 9001,
            'orderStatus' => 5, 'executedVolume' => 200000, 'tradeData' => ['symbolId' => 20, 'tradeSide' => 1]];
        if ($evidence === 'positionId') {
            $order['positionId'] = 9002;
        } elseif (! $valid && $evidence !== 'duplicate') {
            $order['tradeData'][$evidence] = $evidence === 'symbolId' ? 21 : 2;
        }
        $broker->orderHistory = $evidence === 'duplicate' ? [$order, [...$order, 'orderId' => 78]] : [$order];

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->opens);
        $this->assertSame($valid ? 'filled' : 'unknown', $command->fresh()->status);
        $this->assertSame($valid ? 200000 : 0, CTraderCopy::sole()->follower_initial_volume);
        $this->assertSame($valid ? 1 : 0, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame($valid ? 0 : 1, BillingUsagePeriod::sole()->reserved_count);
    }

    public static function historicalOrderEvidence(): array
    {
        return [['valid', true], ['symbolId', false], ['tradeSide', false], ['positionId', false], ['duplicate', false]];
    }

    /** @return array{CTraderConnection, TradingAccount, TradingAccount, CopyRule, AliasBrokerFake, string} */
    private function scenario(): array
    {
        $this->freezeTime();
        $connection = CTraderConnection::factory()->create();
        $accounts = [];
        foreach (['101', '102'] as $brokerId) {
            $accounts[] = TradingAccount::create([
                'user_id' => $connection->user_id, 'ctrader_connection_id' => $connection->id,
                'name' => 'Demo '.$brokerId, 'login' => $brokerId, 'broker_account_id' => $brokerId,
                'platform' => 'ctrader', 'mode' => 'ctrader_demo', 'broker' => 'cTrader demo', 'account_type' => 'HEDGED',
            ])->refresh();
        }
        [$master, $follower] = $accounts;
        foreach ([[$master, '10', 'EURUSD.m'], [$follower, '20', 'EURUSD.a']] as [$account, $symbolId, $name]) {
            CTraderSymbol::factory()->create([
                'trading_account_id' => $account->id, 'broker_symbol_id' => $symbolId, 'name' => $name,
                'lot_size' => 10000000, 'min_volume' => 100000, 'max_volume' => 1000000000, 'step_volume' => 100000,
                'digits' => 5, 'base_currency' => 'EUR', 'quote_currency' => 'USD',
            ]);
        }
        $rule = CopyRule::create([
            'user_id' => $connection->user_id, 'master_account_id' => $master->id, 'follower_account_id' => $follower->id,
            'multiplier_bps' => 5000, 'symbols' => ['EURUSD'], 'created_at' => now()->subSeconds(5),
            'symbol_mappings' => ['EURUSD' => ['master' => 'EURUSD.m', 'follower' => 'EURUSD.a']],
        ]);
        $broker = new AliasBrokerFake;
        $broker->positions['101']['7001'] = [
            'positionId' => 7001, 'positionStatus' => 1,
            'tradeData' => ['symbolId' => 10, 'volume' => 1000000, 'tradeSide' => 1, 'openTimestamp' => now()->subSecond()->getTimestampMs()],
        ];
        $lease = (string) Str::uuid();
        $this->assertTrue(app(ConnectionLease::class)->acquire($connection->id, $lease));

        return [$connection, $master, $follower, $rule, $broker, $lease];
    }

    private function cycle(CTraderConnection $connection, AliasBrokerFake $broker, string $lease): void
    {
        app(DemoCopier::class)->cycle($connection, $broker, 'fake-token', $lease);
    }

    private function loseOpeningReply(CTraderConnection $connection, AliasBrokerFake $broker, string $lease): void
    {
        $broker->loseReplyAfterOpening = true;
        try {
            $this->cycle($connection, $broker, $lease);
            $this->fail('Expected uncertain broker execution.');
        } catch (AmbiguousResult) {
            $this->assertSame('unknown', CTraderCommand::sole()->status);
        }
    }
}

class AliasBrokerFake implements DemoClientContract
{
    public array $positions = ['101' => [], '102' => []];

    public array $orderHistory = [];

    public int $opens = 0;

    public int $closes = 0;

    public int $amends = 0;

    public bool $loseReplyAfterOpening = false;

    public ?Closure $replyMutation = null;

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
            return ['ctidTraderAccountId' => (int) $accountId];
        }
        if ($type === 2124) {
            return ['ctidTraderAccountId' => (int) $accountId, 'position' => array_values($this->positions[$accountId]), 'order' => []];
        }
        if (in_array($type, [2175, 2183], true)) {
            return ['ctidTraderAccountId' => (int) $accountId, 'order' => $this->orderHistory, 'hasMore' => false];
        }
        if ($type === 2106) {
            $this->opens++;
            $positionId = (string) (9000 + $this->opens);
            $position = ['positionId' => (int) $positionId, 'positionStatus' => 1,
                'tradeData' => ['symbolId' => $payload['symbolId'], 'volume' => $payload['volume'], 'tradeSide' => $payload['tradeSide'], 'label' => $payload['label']]];
            $this->positions[$accountId][$positionId] = $position;
            if ($this->loseReplyAfterOpening) {
                $this->loseReplyAfterOpening = false;
                throw new AmbiguousResult($messageId);
            }
        } elseif ($type === 2111) {
            $this->closes++;
            $positionId = (string) $payload['positionId'];
            $position = $this->positions[$accountId][$positionId];
            $position['tradeData']['volume'] -= $payload['volume'];
            if ($position['tradeData']['volume'] === 0) {
                unset($this->positions[$accountId][$positionId]);
                $position['positionStatus'] = 2;
            } else {
                $this->positions[$accountId][$positionId] = $position;
            }
        } elseif ($type === 2110) {
            $this->amends++;
            $positionId = (string) $payload['positionId'];
            $position = $this->positions[$accountId][$positionId];
            $position['stopLoss'] = $payload['stopLoss'];
            $position['takeProfit'] = $payload['takeProfit'];
            $this->positions[$accountId][$positionId] = $position;
        } else {
            throw new RuntimeException('Unexpected protocol type '.$type);
        }

        $reply = ['ctidTraderAccountId' => (int) $accountId, 'executionType' => $type === 2110 ? 4 : 3,
            'position' => $position, 'order' => ['orderId' => 10001]];

        return $this->replyMutation ? ($this->replyMutation)($reply) : $reply;
    }
}
