<?php

namespace Tests\Feature;

use App\Models\BillingUsage;
use App\Models\BillingUsagePeriod;
use App\Models\CopyRule;
use App\Models\CTraderCommand;
use App\Models\CTraderConnection;
use App\Models\CTraderCopy;
use App\Models\CTraderPendingOrder;
use App\Models\CTraderSymbol;
use App\Models\TradingAccount;
use App\Models\User;
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\DemoCopier;
use App\Trading\CTrader\PendingOrderCopier;
use App\Trading\CTrader\ProtocolException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CTraderPendingOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_place_is_durable_idempotent_and_reserves_one_trade_without_holding_application_locks_during_broker_io(): void
    {
        $scenario = $this->scenario();
        $target = $this->place($scenario);

        $this->assertSame('accepted', CTraderCommand::sole()->status);
        $this->assertSame('order-101', CTraderCopy::sole()->master_position_id);
        $this->assertSame('201', CTraderPendingOrder::sole()->target_order_id);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->consumed_count);
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldNotReceive('request');

        $this->cycle($scenario, $client, [$scenario['source']], [$target]);

        $this->assertDatabaseCount('ctrader_commands', 1);
        $this->assertDatabaseCount('ctrader_pending_orders', 1);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
    }

    public function test_pending_price_and_volume_amendment_preserves_identity_and_its_original_quota_reservation(): void
    {
        $scenario = $this->scenario();
        $target = $this->place($scenario);
        $source = $scenario['source'];
        $source['limitPrice'] = 1.09;
        $source['tradeData']['volume'] = 2000000;
        $client = Mockery::mock(DemoClientContract::class);
        $baseline = DB::transactionLevel();
        $client->shouldReceive('request')->once()->andReturnUsing(function (int $type, array $payload) use ($target, $baseline): array {
            $this->assertSame(2109, $type);
            $this->assertSame($baseline, DB::transactionLevel());
            $this->assertSame(201, $payload['orderId']);
            $this->assertSame(2000000, $payload['volume']);
            $target['limitPrice'] = $payload['limitPrice'];
            $target['tradeData']['volume'] = $payload['volume'];

            return ['ctidTraderAccountId' => 200, 'executionType' => 5, 'order' => $target];
        });

        $this->cycle($scenario, $client, [$source], [$target]);

        $this->assertDatabaseHas('ctrader_commands', ['kind' => 'pending_amend', 'status' => 'filled', 'requested_volume' => 2000000]);
        $this->assertSame(2000000, CTraderCommand::where('kind', 'open')->sole()->requested_volume);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
        $this->assertDatabaseCount('billing_usages', 1);
    }

    public function test_known_source_cancellation_cancels_the_replica_and_releases_quota_only_after_broker_confirmation(): void
    {
        $scenario = $this->scenario();
        $target = $this->place($scenario);
        $source = [...$scenario['source'], 'orderStatus' => 5];
        $cancelled = [...$target, 'orderStatus' => 5];
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->twice()->andReturnUsing(fn (int $type, array $payload): array => match ($type) {
            2181 => ['ctidTraderAccountId' => 100, 'order' => $source],
            2108 => ['ctidTraderAccountId' => 200, 'executionType' => 5, 'order' => $cancelled],
            default => throw new RuntimeException('Unexpected broker request'),
        });

        $this->cycle($scenario, $client, [], [$target]);

        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
        $this->assertSame('released', BillingUsage::sole()->status);
        $this->assertDatabaseHas('ctrader_commands', ['kind' => 'pending_cancel', 'status' => 'filled']);
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->twice()->andReturnUsing(fn (int $type, array $payload): array => ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'order' => $payload['orderId'] === 101 ? $source : $cancelled]);

        $this->assertSame([], $this->cycle($scenario, $client, [], []));
        $this->assertSame('finished', CTraderPendingOrder::sole()->status);
        $this->assertSame('closed', CTraderCopy::sole()->status);
    }

    public function test_two_confirmed_fills_handoff_to_the_existing_position_copy_without_another_market_order(): void
    {
        $scenario = $this->scenario();
        $target = $this->place($scenario);
        $source = [...$scenario['source'], 'orderStatus' => 2, 'executedVolume' => 1000000, 'positionId' => 501];
        $target = [...$target, 'orderStatus' => 2, 'executedVolume' => 1000000, 'positionId' => 601];
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->twice()->andReturnUsing(fn (int $type, array $payload): array => ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'order' => $payload['orderId'] === 101 ? $source : $target]);
        $snapshots = [$scenario['master']->id => ['501' => $this->position($source)], $scenario['follower']->id => ['601' => $this->position($target)]];

        $this->assertSame([], $this->cycle($scenario, $client, [], [], $snapshots));

        $copy = CTraderCopy::sole();
        $this->assertSame('501', $copy->master_position_id);
        $this->assertSame('601', $copy->follower_position_id);
        $this->assertSame(1000000, $copy->master_initial_volume);
        $this->assertSame(1000000, $copy->follower_initial_volume);
        $this->assertSame('open', $copy->status);
        $this->assertSame('handed_off', CTraderPendingOrder::sole()->status);
        $this->assertSame('filled', CTraderCommand::sole()->status);
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertDatabaseCount('ctrader_copies', 1);
        $this->assertDatabaseCount('ctrader_commands', 1);
    }

    public function test_unknown_place_never_resends_and_can_be_reconciled_by_its_exact_client_id_and_label(): void
    {
        $scenario = $this->scenario();
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->once()->andThrow(new RuntimeException('timeout'));

        $this->cycle($scenario, $client, [$scenario['source']], []);

        $command = CTraderCommand::sole();
        $this->assertSame('unknown', $command->status);
        $this->assertNull(CTraderPendingOrder::sole()->target_order_id);
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->once()->with(2175, Mockery::type('array'), 2176)->andReturn(['ctidTraderAccountId' => 200, 'hasMore' => false, 'order' => []]);
        $this->assertSame([$scenario['master']->id], $this->cycle($scenario, $client, [$scenario['source']], []));
        $target = $this->target($command->payload);
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldNotReceive('request');

        $this->cycle($scenario, $client, [$scenario['source']], [$target]);

        $this->assertSame('accepted', $command->fresh()->status);
        $this->assertSame('201', CTraderPendingOrder::sole()->target_order_id);
        $this->assertDatabaseCount('ctrader_commands', 1);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
    }

    public function test_stop_orders_with_broker_expiration_preserve_their_protocol_type_and_deadline(): void
    {
        $scenario = $this->scenario();
        $scenario['source']['orderType'] = 'STOP';
        $scenario['source']['timeInForce'] = 'GOOD_TILL_DATE';
        $scenario['source']['stopPrice'] = 1.15;
        $scenario['source']['expirationTimestamp'] = now()->addHour()->getTimestampMs();
        unset($scenario['source']['limitPrice']);

        $target = $this->place($scenario);

        $this->assertSame(3, $target['orderType']);
        $this->assertSame(1, $target['timeInForce']);
        $this->assertSame(1.15, $target['stopPrice']);
        $this->assertSame($scenario['source']['expirationTimestamp'], $target['expirationTimestamp']);
    }

    #[DataProvider('blockedPlacements')]
    public function test_unsupported_sources_pauses_and_risk_caps_cannot_prepare_an_order_or_reserve_billing(string $change): void
    {
        $scenario = $this->scenario();
        $positions = [];
        match ($change) {
            'feature disabled' => config(['ctrader.copy_pending_orders' => false]),
            'owner pause' => User::whereKey($scenario['connection']->user_id)->update(['copy_paused' => true]),
            'rule disabled' => $scenario['rule']->update(['enabled' => false]),
            'netted master' => $scenario['master']->update(['account_type' => 'NETTED']),
            'netted follower' => $scenario['follower']->update(['account_type' => 'NETTED']),
            'order maximum' => $scenario['follower']->update(['max_order_micros' => 50000]),
            'symbol maximum' => $scenario['follower']->update(['max_symbol_exposure_micros' => 50000]),
            'account maximum' => $scenario['follower']->update(['max_exposure_micros' => 50000]),
            'economic policy' => $scenario['rule']->update(['risk_policy' => ['mode' => 'equity_proportional']]),
            'economic limits' => $scenario['follower']->update(['risk_limits' => ['currency' => 'USD', 'max_trade_risk' => '10']]),
            'time window' => $scenario['rule']->update(['opening_policy' => ['sides' => ['buy', 'sell'], 'windows' => [['day' => 1, 'start_minute' => 0, 'end_minute' => 1440]]]]),
            'preexisting order' => $scenario['source']['tradeData']['openTimestamp'] = now()->subMinute()->getTimestampMs(),
            'stop limit' => $scenario['source']['orderType'] = 6,
            'relative protection' => $scenario['source']['relativeStopLoss'] = 100000,
            'position increase' => $scenario['source']['positionId'] = 501,
            'missing time policy' => $scenario['source']['timeInForce'] = null,
            'expired' => [$scenario['source']['timeInForce'] = 1, $scenario['source']['expirationTimestamp'] = now()->subSecond()->getTimestampMs()],
            'price precision' => $scenario['source']['limitPrice'] = 1.100001,
            'position maximum' => [$scenario['follower']->update(['max_open_positions' => 1]), $positions = ['800' => ['positionId' => 800, 'tradeData' => ['symbolId' => 1, 'volume' => 100000, 'tradeSide' => 1]]]],
        };
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldNotReceive('request');

        $this->cycle($scenario, $client, [$scenario['source']], [], [$scenario['master']->id => [], $scenario['follower']->id => $positions]);

        $this->assertDatabaseCount('ctrader_commands', 0);
        $this->assertDatabaseCount('ctrader_pending_orders', 0);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public static function blockedPlacements(): array
    {
        return array_map(fn (string $change): array => [$change], ['feature disabled', 'owner pause', 'rule disabled', 'netted master', 'netted follower',
            'order maximum', 'symbol maximum', 'account maximum', 'economic policy', 'economic limits', 'time window', 'preexisting order', 'stop limit',
            'relative protection', 'position increase', 'missing time policy', 'expired', 'price precision', 'position maximum']);
    }

    public function test_disabling_the_feature_still_cancels_existing_pending_orders_and_later_binds_the_source_without_a_market_fallback(): void
    {
        $scenario = $this->scenario();
        $target = $this->place($scenario);
        config(['ctrader.copy_pending_orders' => false]);
        $cancelled = [...$target, 'orderStatus' => 5];
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->once()->with(2108, Mockery::type('array'), 2126, Mockery::type('string'))
            ->andReturn(['ctidTraderAccountId' => 200, 'order' => $cancelled]);

        $this->cycle($scenario, $client, [$scenario['source']], [$target]);

        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
        $source = [...$scenario['source'], 'orderStatus' => 2, 'executedVolume' => 1000000, 'positionId' => 501];
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->twice()->andReturnUsing(fn (int $type, array $payload): array => ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'order' => $payload['orderId'] === 101 ? $source : $cancelled]);

        $this->cycle($scenario, $client, [], []);

        $this->assertSame('501', CTraderCopy::sole()->master_position_id);
        $this->assertSame('ignored', CTraderCopy::sole()->status);
        $this->assertSame('handed_off', CTraderPendingOrder::sole()->status);
        $this->assertDatabaseCount('ctrader_commands', 2);
    }

    public function test_known_broker_refusal_releases_the_reservation_and_never_resends_the_same_pending_place(): void
    {
        $scenario = $this->scenario();
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->once()->andThrow(new ProtocolException('TRADING_BAD_VOLUME'));

        $this->cycle($scenario, $client, [$scenario['source']], []);

        $this->assertSame('rejected', CTraderCommand::sole()->status);
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldNotReceive('request');
        $this->cycle($scenario, $client, [$scenario['source']], []);
        $this->assertDatabaseCount('ctrader_commands', 1);
    }

    public function test_lease_loss_after_send_keeps_an_unknown_intent_and_reservation_for_the_next_worker(): void
    {
        $scenario = $this->scenario();
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->once()->andReturnUsing(function (int $type, array $payload) use ($scenario): array {
            CTraderConnection::whereKey($scenario['connection']->id)->update(['lease_owner' => 'another-worker']);

            return ['ctidTraderAccountId' => 200, 'order' => $this->target($payload)];
        });

        $this->cycle($scenario, $client, [$scenario['source']], []);

        $this->assertSame('unknown', CTraderCommand::sole()->status);
        $this->assertNull(CTraderPendingOrder::sole()->target_order_id);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_paginated_history_and_mismatched_labels_never_adopt_an_unknown_broker_order(): void
    {
        $scenario = $this->scenario();
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->once()->andThrow(new RuntimeException('timeout'));
        $this->cycle($scenario, $client, [$scenario['source']], []);
        $target = $this->target(CTraderCommand::sole()->payload);
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->once()->andReturn(['ctidTraderAccountId' => 200, 'hasMore' => true, 'order' => [$target]]);

        $this->cycle($scenario, $client, [$scenario['source']], []);

        $this->assertNull(CTraderPendingOrder::sole()->target_order_id);
        $target['tradeData']['label'] = 'foreign-label';
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldNotReceive('request');

        $this->cycle($scenario, $client, [$scenario['source']], [$target]);

        $this->assertSame('needs_review', CTraderPendingOrder::sole()->status);
        $this->assertNull(CTraderPendingOrder::sole()->target_order_id);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
    }

    public function test_an_unknown_amendment_waits_for_matching_broker_state_and_is_never_replayed(): void
    {
        $scenario = $this->scenario();
        $target = $this->place($scenario);
        $source = [...$scenario['source'], 'limitPrice' => 1.09];
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->once()->andThrow(new RuntimeException('timeout'));
        $this->cycle($scenario, $client, [$source], [$target]);
        $amend = CTraderCommand::where('kind', 'pending_amend')->sole();
        $this->assertSame('unknown', $amend->status);
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldNotReceive('request');

        $this->cycle($scenario, $client, [$source], [$target]);

        $this->assertSame('unknown', $amend->fresh()->status);
        $target['limitPrice'] = 1.09;
        $this->cycle($scenario, $client, [$source], [$target]);
        $this->assertSame('filled', $amend->fresh()->status);
        $this->assertDatabaseCount('ctrader_commands', 2);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
    }

    public function test_an_unknown_cancel_keeps_quota_until_the_broker_reports_terminal_cancellation(): void
    {
        $scenario = $this->scenario();
        $target = $this->place($scenario);
        config(['ctrader.copy_pending_orders' => false]);
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->once()->andThrow(new RuntimeException('timeout'));
        $this->cycle($scenario, $client, [$scenario['source']], [$target]);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldNotReceive('request');
        $this->cycle($scenario, $client, [$scenario['source']], [$target]);
        $this->assertDatabaseCount('ctrader_commands', 2);
        $cancelled = [...$target, 'orderStatus' => 5];
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->once()->with(2181, Mockery::type('array'), 2182)->andReturn(['ctidTraderAccountId' => 200, 'order' => $cancelled]);

        $this->cycle($scenario, $client, [$scenario['source']], []);

        $this->assertSame('filled', CTraderCommand::where('kind', 'pending_cancel')->sole()->status);
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
    }

    public function test_lowering_a_live_volume_cap_cancels_the_existing_pending_order_instead_of_waiting_for_its_trigger(): void
    {
        $scenario = $this->scenario();
        $target = $this->place($scenario);
        $scenario['follower']->update(['max_order_micros' => 50000]);
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->once()->with(2108, Mockery::type('array'), 2126, Mockery::type('string'))
            ->andReturn(['ctidTraderAccountId' => 200, 'order' => [...$target, 'orderStatus' => 5]]);

        $this->cycle($scenario, $client, [$scenario['source']], [$target]);

        $this->assertDatabaseHas('ctrader_commands', ['kind' => 'pending_cancel', 'status' => 'filled']);
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
    }

    public function test_a_partial_target_fill_cancels_the_remainder_and_consumes_only_one_trade(): void
    {
        $scenario = $this->scenario();
        $target = $this->place($scenario);
        $target = [...$target, 'executedVolume' => 500000, 'positionId' => 601];
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->once()->with(2108, Mockery::type('array'), 2126, Mockery::type('string'))
            ->andReturn(['ctidTraderAccountId' => 200, 'order' => [...$target, 'orderStatus' => 5]]);

        $this->cycle($scenario, $client, [$scenario['source']], [$target], [$scenario['master']->id => [], $scenario['follower']->id => ['601' => $this->position($target)]]);

        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame('order-101', CTraderCopy::sole()->master_position_id);
        $this->assertSame('accepted', CTraderCommand::where('kind', 'open')->sole()->status);
        $this->assertDatabaseHas('ctrader_commands', ['kind' => 'pending_cancel', 'status' => 'filled']);
    }

    public function test_a_filled_replica_is_closed_by_the_main_copier_after_a_proven_unfilled_master_cancellation(): void
    {
        $scenario = $this->scenario();
        $target = $this->place($scenario);
        $target = [...$target, 'orderStatus' => 2, 'executedVolume' => 1000000, 'positionId' => 601];
        $cancelledSource = [...$scenario['source'], 'orderStatus' => 5];
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->twice()->andReturnUsing(fn (int $type, array $payload): array => ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'order' => $payload['orderId'] === 101 ? $cancelledSource : $target]);
        $snapshots = [$scenario['master']->id => [], $scenario['follower']->id => ['601' => $this->position($target)]];
        $this->cycle($scenario, $client, [], [], $snapshots);
        $this->assertSame('cancelled-order-101', CTraderCopy::sole()->master_position_id);
        $this->assertSame('open', CTraderCopy::sole()->status);
        $client = $this->followingClient($scenario, [], ['601' => $this->position($target)], 1000000);

        app(DemoCopier::class)->cycle($scenario['connection'], $client, 'fake-token', $scenario['connection']->lease_owner);

        $this->assertSame('closed', CTraderCopy::sole()->status);
        $this->assertDatabaseHas('ctrader_commands', ['kind' => 'close', 'status' => 'filled', 'requested_volume' => 1000000]);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_a_partial_master_fill_preserves_requested_baselines_so_main_following_trims_an_excess_replica(): void
    {
        $scenario = $this->scenario();
        $target = $this->place($scenario);
        $source = [...$scenario['source'], 'orderStatus' => 5, 'executedVolume' => 500000, 'positionId' => 501];
        $target = [...$target, 'orderStatus' => 2, 'executedVolume' => 1000000, 'positionId' => 601];
        $sourcePosition = $this->position($source);
        $sourcePosition['tradeData']['volume'] = 500000;
        $targetPosition = $this->position($target);
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->twice()->andReturnUsing(fn (int $type, array $payload): array => ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'order' => $payload['orderId'] === 101 ? $source : $target]);
        $this->cycle($scenario, $client, [], [], [$scenario['master']->id => ['501' => $sourcePosition], $scenario['follower']->id => ['601' => $targetPosition]]);
        $this->assertSame(1000000, CTraderCopy::sole()->master_initial_volume);
        $this->assertSame(1000000, CTraderCopy::sole()->follower_initial_volume);
        $client = $this->followingClient($scenario, ['501' => $sourcePosition], ['601' => $targetPosition], 500000);

        app(DemoCopier::class)->cycle($scenario['connection'], $client, 'fake-token', $scenario['connection']->lease_owner);

        $this->assertSame(500000, CTraderCopy::sole()->follower_volume);
        $this->assertDatabaseHas('ctrader_commands', ['kind' => 'close', 'status' => 'filled', 'requested_volume' => 500000]);
        $this->assertDatabaseCount('ctrader_copies', 1);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_a_history_fill_without_an_authoritative_follower_position_is_never_mistaken_for_a_closed_trade(): void
    {
        $scenario = $this->scenario();
        $target = $this->place($scenario);
        $source = [...$scenario['source'], 'orderStatus' => 2, 'executedVolume' => 1000000, 'positionId' => 501];
        $target = [...$target, 'orderStatus' => 2, 'executedVolume' => 1000000, 'positionId' => 601];
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->twice()->andReturnUsing(fn (int $type, array $payload): array => ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'order' => $payload['orderId'] === 101 ? $source : $target]);

        $this->assertSame([$scenario['master']->id], $this->cycle($scenario, $client, [], []));

        $this->assertSame('needs_review', CTraderPendingOrder::sole()->status);
        $this->assertSame('order-101', CTraderCopy::sole()->master_position_id);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame('accepted', CTraderCommand::sole()->status);
    }

    public function test_rollback_cannot_erase_the_durable_identity_of_a_pending_order(): void
    {
        $scenario = $this->scenario();
        $this->place($scenario);
        $migration = require database_path('migrations/2026_12_08_195143_create_ctrader_pending_orders_table.php');

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_main_worker_places_a_pending_replica_hands_off_its_fills_and_closes_it_without_any_market_open(): void
    {
        $scenario = $this->scenario();
        $phase = 1;
        $target = [];
        $newOrderTypes = [];
        $closes = 0;
        $source = [...$scenario['source'], 'orderStatus' => 2, 'executedVolume' => 1000000, 'positionId' => 501];
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->times(16)->andReturnUsing(function (int $type, array $payload) use (&$phase, &$target, &$newOrderTypes, &$closes, $source, $scenario): array {
            if ($type === 2102) {
                return ['ctidTraderAccountId' => $payload['ctidTraderAccountId']];
            }
            if ($type === 2124) {
                $master = $payload['ctidTraderAccountId'] === 100;
                $positions = $phase === 1 ? [] : ($master ? ($phase === 2 ? [$this->position($source)] : []) : [$this->position($target)]);

                return ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'position' => $positions, 'order' => $phase === 1 && $master ? [$scenario['source']] : []];
            }
            if ($type === 2106) {
                $newOrderTypes[] = $payload['orderType'];
                $target = $this->target($payload);

                return ['ctidTraderAccountId' => 200, 'order' => $target];
            }
            if ($type === 2181) {
                return ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'order' => $payload['orderId'] === 101 ? $source : $target];
            }
            $this->assertSame(2111, $type);
            $closes++;
            $closed = $this->position($target);
            $closed['positionStatus'] = 2;
            $closed['tradeData']['volume'] = 0;

            return ['ctidTraderAccountId' => 200, 'position' => $closed, 'order' => ['orderId' => 301]];
        });
        $copier = app(DemoCopier::class);

        $copier->cycle($scenario['connection'], $client, 'fake-token', $scenario['connection']->lease_owner);

        $this->assertSame([2], $newOrderTypes);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
        $phase = 2;
        $target = [...$target, 'orderStatus' => 2, 'executedVolume' => 1000000, 'positionId' => 601];
        $copier->cycle($scenario['connection'], $client, 'fake-token', $scenario['connection']->lease_owner);
        $this->assertSame('501', CTraderCopy::sole()->master_position_id);
        $this->assertSame('handed_off', CTraderPendingOrder::sole()->status);
        $phase = 3;
        $copier->cycle($scenario['connection'], $client, 'fake-token', $scenario['connection']->lease_owner);

        $this->assertSame([2], $newOrderTypes);
        $this->assertSame(1, $closes);
        $this->assertSame('closed', CTraderCopy::sole()->status);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertDatabaseCount('ctrader_copies', 1);
    }

    public function test_a_cancel_racing_with_a_fill_consumes_quota_and_marks_the_cancel_superseded_instead_of_claiming_success(): void
    {
        $scenario = $this->scenario();
        $target = $this->place($scenario);
        config(['ctrader.copy_pending_orders' => false]);
        $filled = [...$target, 'orderStatus' => 2, 'executedVolume' => 1000000, 'positionId' => 601];
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->once()->with(2108, Mockery::type('array'), 2126, Mockery::type('string'))
            ->andReturn(['ctidTraderAccountId' => 200, 'executionType' => 3, 'order' => $filled]);

        $this->cycle($scenario, $client, [$scenario['source']], [$target]);

        $this->assertDatabaseHas('ctrader_commands', ['kind' => 'pending_cancel', 'status' => 'superseded']);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
        $this->assertSame('accepted', CTraderCommand::where('kind', 'open')->sole()->status);
        $this->assertSame('order-101', CTraderCopy::sole()->master_position_id);
    }

    public function test_a_lease_lost_before_preparation_cannot_create_an_intent_or_charge_quota(): void
    {
        $scenario = $this->scenario();
        CTraderConnection::whereKey($scenario['connection']->id)->update(['lease_owner' => 'another-worker']);
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldNotReceive('request');

        try {
            $this->cycle($scenario, $client, [$scenario['source']], []);
            $this->fail('A worker without its lease cannot prepare an order.');
        } catch (RuntimeException $exception) {
            $this->assertSame('ctrader_worker_lease_lost', $exception->getMessage());
        }

        $this->assertDatabaseCount('ctrader_commands', 0);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    #[DataProvider('changedIdentities')]
    public function test_changed_broker_order_identity_is_quarantined_without_another_request_or_refund(string $side, string $field): void
    {
        $scenario = $this->scenario();
        $target = $this->place($scenario);
        $source = $scenario['source'];
        if ($side === 'source') {
            $source['tradeData'][$field] = 2;
        } else {
            $target['tradeData'][$field] = $field === 'label' ? 'foreign-label' : 2;
        }
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldNotReceive('request');

        $this->assertSame([$scenario['master']->id], $this->cycle($scenario, $client, [$source], [$target]));

        $this->assertSame('needs_review', CTraderPendingOrder::sole()->status);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
        $this->assertDatabaseCount('ctrader_commands', 1);
    }

    public static function changedIdentities(): array
    {
        return [['source', 'symbolId'], ['source', 'tradeSide'], ['target', 'symbolId'], ['target', 'tradeSide'], ['target', 'label']];
    }

    public function test_a_place_response_with_an_unrequested_volume_is_not_adopted_as_a_confirmed_order(): void
    {
        $scenario = $this->scenario();
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->once()->andReturnUsing(function (int $type, array $payload): array {
            $target = $this->target($payload);
            $target['tradeData']['volume'] = 2000000;

            return ['ctidTraderAccountId' => 200, 'order' => $target];
        });

        $this->cycle($scenario, $client, [$scenario['source']], []);

        $this->assertSame('unknown', CTraderCommand::sole()->status);
        $this->assertSame(1000000, CTraderCommand::sole()->requested_volume);
        $this->assertNull(CTraderPendingOrder::sole()->target_order_id);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
    }

    private function followingClient(array $scenario, array $sourcePositions, array $targetPositions, int $closingVolume): DemoClientContract
    {
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->times(5)->andReturnUsing(function (int $type, array $payload) use ($sourcePositions, $targetPositions, $closingVolume): array {
            if ($type === 2102) {
                return ['ctidTraderAccountId' => $payload['ctidTraderAccountId']];
            }
            if ($type === 2124) {
                return ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'position' => array_values($payload['ctidTraderAccountId'] === 100 ? $sourcePositions : $targetPositions), 'order' => []];
            }
            $this->assertSame(2111, $type);
            $this->assertSame($closingVolume, $payload['volume']);
            $position = $targetPositions['601'];
            $position['tradeData']['volume'] -= $closingVolume;
            $position['positionStatus'] = $position['tradeData']['volume'] === 0 ? 2 : 1;

            return ['ctidTraderAccountId' => 200, 'position' => $position, 'order' => ['orderId' => 301]];
        });

        return $client;
    }

    private function scenario(): array
    {
        $this->freezeTime();
        config(['ctrader.copy_pending_orders' => true]);
        $connection = CTraderConnection::factory()->create(['lease_owner' => (string) Str::uuid(), 'lease_expires_at' => now()->addMinute()]);
        $accounts = [];
        foreach (['100', '200'] as $login) {
            $accounts[] = TradingAccount::create(['user_id' => $connection->user_id, 'ctrader_connection_id' => $connection->id,
                'name' => 'Demo '.$login, 'login' => $login, 'broker_account_id' => $login, 'platform' => 'ctrader', 'mode' => 'ctrader_demo', 'broker' => 'cTrader demo', 'account_type' => 'HEDGED'])->refresh();
            CTraderSymbol::factory()->create(['trading_account_id' => $accounts[array_key_last($accounts)]->id, 'digits' => 5, 'base_currency' => 'EUR', 'quote_currency' => 'USD']);
        }
        [$master, $follower] = $accounts;
        $rule = CopyRule::create(['user_id' => $connection->user_id, 'master_account_id' => $master->id, 'follower_account_id' => $follower->id,
            'symbols' => ['EURUSD'], 'multiplier_bps' => 10000, 'created_at' => now()->subSeconds(10)]);
        $source = ['orderId' => 101, 'orderType' => 2, 'orderStatus' => 1, 'timeInForce' => 2, 'limitPrice' => 1.1, 'stopLoss' => 1.0, 'takeProfit' => 1.2, 'executedVolume' => 0,
            'tradeData' => ['symbolId' => 1, 'tradeSide' => 1, 'volume' => 1000000, 'openTimestamp' => now()->subSecond()->getTimestampMs()]];

        return compact('connection', 'master', 'follower', 'rule', 'source');
    }

    private function place(array $scenario): array
    {
        $client = Mockery::mock(DemoClientContract::class);
        $target = [];
        $baseline = DB::transactionLevel();
        $client->shouldReceive('request')->once()->andReturnUsing(function (int $type, array $payload, int $expected, string $messageId) use (&$target, $baseline): array {
            $this->assertSame(2106, $type);
            $this->assertSame(2126, $expected);
            $this->assertSame($baseline, DB::transactionLevel());
            $this->assertSame($payload['clientOrderId'], $messageId);
            $target = $this->target($payload);

            return ['ctidTraderAccountId' => 200, 'executionType' => 2, 'order' => $target];
        });

        $this->cycle($scenario, $client, [$scenario['source']], []);

        return $target;
    }

    private function target(array $payload): array
    {
        return ['orderId' => 201, 'orderType' => $payload['orderType'], 'orderStatus' => 1, 'timeInForce' => $payload['timeInForce'],
            ...array_intersect_key($payload, array_flip(['limitPrice', 'stopPrice', 'stopLoss', 'takeProfit', 'expirationTimestamp'])),
            'executedVolume' => 0, 'clientOrderId' => $payload['clientOrderId'], 'tradeData' => ['symbolId' => $payload['symbolId'], 'tradeSide' => $payload['tradeSide'],
                'volume' => $payload['volume'], 'label' => $payload['label'], 'openTimestamp' => now()->getTimestampMs()]];
    }

    private function cycle(array $scenario, DemoClientContract $client, array $sourceOrders, array $targetOrders, ?array $snapshots = null): array
    {
        return app(PendingOrderCopier::class)->cycle($scenario['connection'], collect([$scenario['master'], $scenario['follower']])->keyBy('id'),
            $snapshots ?? [$scenario['master']->id => [], $scenario['follower']->id => []], [$scenario['master']->id => $sourceOrders, $scenario['follower']->id => $targetOrders], $client, $scenario['connection']->lease_owner);
    }

    private function position(array $order): array
    {
        return ['positionId' => $order['positionId'], 'positionStatus' => 1, 'tradeData' => $order['tradeData']];
    }
}
