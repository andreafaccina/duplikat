<?php

namespace Tests\Feature;

use App\Models\BillingUsagePeriod;
use App\Models\CopyRule;
use App\Models\CTraderConnection;
use App\Models\CTraderSymbol;
use App\Models\TerminalCommand;
use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Models\TradingAccount;
use App\Models\User;
use App\Trading\CTrader\ConnectionLease;
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\DemoCopier;
use App\Trading\CTrader\ProtocolException;
use App\Trading\MasterSources;
use App\Trading\PositionSlices;
use App\Trading\Terminal\TerminalCoordinator;
use App\Trading\Terminal\TerminalDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CrossPlatformCopyTest extends TestCase
{
    use RefreshDatabase;

    public function test_cross_conversion_reads_the_terminal_snapshot_once_for_a_batch_of_positions(): void
    {
        [, , $link] = $this->scenario(true);
        $positions = [];
        for ($index = 1; $index <= 50; $index++) {
            $positions[] = [...$this->position(), 'position_ref' => 'batch-'.$index, 'ticket' => (string) (7000 + $index)];
        }
        $link->snapshot->update(['positions' => $positions]);
        $account = $link->account->fresh();
        $reads = 0;
        DB::listen(function ($query) use (&$reads): void {
            if (str_starts_with(strtolower($query->sql), 'select') && (str_contains($query->sql, 'terminal_links') || str_contains($query->sql, 'terminal_snapshots'))) {
                $reads++;
            }
        });
        $converted = app(MasterSources::class)->cTraderPositions($account);
        $this->assertCount(50, $converted);
        $this->assertSame(1000000, $converted['batch-50']['tradeData']['volume']);
        $this->assertSame(2, $reads);
    }

    private function scenario(bool $terminalMaster): array
    {
        $this->freezeTime();
        $connection = CTraderConnection::factory()->create(['status' => 'connected']);
        $account = TradingAccount::create(['user_id' => $connection->user_id, 'ctrader_connection_id' => $connection->id,
            'name' => 'cTrader demo', 'login' => '102', 'broker_account_id' => '102', 'platform' => 'ctrader',
            'mode' => 'ctrader_demo', 'broker' => 'demo', 'account_type' => 'HEDGED']);
        CTraderSymbol::factory()->create(['trading_account_id' => $account->id, 'digits' => 5]);
        $link = TerminalLink::factory()->online()->create(['user_id' => $connection->user_id]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $link->id, 'positions' => $terminalMaster ? [$this->position()] : []]);
        $rule = CopyRule::create(['user_id' => $connection->user_id, 'master_account_id' => $terminalMaster ? $link->trading_account_id : $account->id,
            'follower_account_id' => $terminalMaster ? $account->id : $link->trading_account_id, 'symbols' => ['EURUSD'],
            'multiplier_bps' => 5000, 'created_at' => now()->subSeconds(5)]);
        $this->assertTrue(app(ConnectionLease::class)->acquire($connection->id, 'cross-test-lease'));

        return [$connection, $account, $link, $rule];
    }

    private function position(): array
    {
        return ['position_ref' => 'mt-source-1', 'ticket' => '7001', 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000,
            'opened_at' => now()->subSecond()->getTimestampMs(), 'stop_loss' => '0', 'take_profit' => '0', 'magic' => 0, 'comment' => ''];
    }

    public function test_terminal_master_opens_and_closes_ctrader_follower_once_during_pause(): void
    {
        [$connection, $account, $link] = $this->scenario(true);
        $broker = new CrossBrokerFake;
        app(DemoCopier::class)->cycle($connection, $broker, 'fake', 'cross-test-lease');
        app(DemoCopier::class)->cycle($connection, $broker, 'fake', 'cross-test-lease');
        $this->assertSame(1, $broker->opens);
        $this->assertSame(500000, $broker->positions['9001']['tradeData']['volume']);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        User::whereKey($connection->user_id)->update(['copy_paused' => true]);
        $link->snapshot->update(['positions' => []]);
        app(DemoCopier::class)->cycle($connection, $broker, 'fake', 'cross-test-lease');
        $this->assertSame([], $broker->positions);
        $this->assertDatabaseHas('ctrader_copies', ['status' => 'closed']);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_ctrader_master_queues_terminal_copy_and_delivery_rechecks_source_snapshot(): void
    {
        [$connection, $account, $link] = $this->scenario(false);
        $broker = new CrossBrokerFake;
        $broker->positions['7001'] = ['positionId' => 7001, 'positionStatus' => 1, 'tradeData' => ['symbolId' => 1, 'volume' => 1000000,
            'tradeSide' => 1, 'openTimestamp' => now()->subSecond()->getTimestampMs()]];
        app(DemoCopier::class)->cycle($connection, $broker, 'fake', 'cross-test-lease');
        $this->assertDatabaseHas('terminal_commands', ['kind' => 'open', 'requested_volume_micros' => 50000, 'status' => 'queued']);
        $line = DB::transaction(fn () => app(TerminalDelivery::class)->claim($link));
        $this->assertStringContainsString('|open|EURUSD|buy|50000|', $line);
        $this->assertDatabaseHas('terminal_commands', ['status' => 'dispatched']);
        $this->assertSame(0, $broker->opens);
    }

    public function test_unavailable_cross_source_does_not_mean_closed_or_allow_delivery(): void
    {
        [$connection, $account, $link] = $this->scenario(false);
        $broker = new CrossBrokerFake;
        $broker->positions['7001'] = ['positionId' => 7001, 'positionStatus' => 1, 'tradeData' => ['symbolId' => 1, 'volume' => 1000000,
            'tradeSide' => 1, 'openTimestamp' => now()->subSecond()->getTimestampMs()]];
        app(DemoCopier::class)->cycle($connection, $broker, 'fake', 'cross-test-lease');
        $connection->update(['status' => 'revoked']);
        DB::transaction(fn () => app(TerminalCoordinator::class)->reconcile($connection->user_id));
        $this->assertNull(DB::transaction(fn () => app(TerminalDelivery::class)->claim($link)));
        $this->assertDatabaseMissing('terminal_commands', ['kind' => 'close']);
        $this->assertSame(0, BillingUsagePeriod::count());
    }

    public function test_fractional_cross_units_are_rejected_without_truncating_the_source(): void
    {
        [, $account] = $this->scenario(false);
        CTraderSymbol::where('trading_account_id', $account->id)->update(['lot_size' => 30000000]);
        app(MasterSources::class)->publish($account, [['positionId' => 7, 'tradeData' => ['symbolId' => 1, 'volume' => 1, 'tradeSide' => 1, 'openTimestamp' => now()->getTimestampMs()]]]);
        $this->assertNull(app(MasterSources::class)->terminal($account));
        $this->assertSame(0, TerminalCommand::count());
    }

    public function test_ctrader_source_metadata_obeys_the_configured_ttl_before_opening_a_terminal_copy(): void
    {
        $this->assertUnavailableSourceMetadataBlocksOpening(-7200, 3600);
    }

    public function test_future_ctrader_source_metadata_cannot_open_a_terminal_copy(): void
    {
        $this->assertUnavailableSourceMetadataBlocksOpening(60, 86400);
    }

    private function assertUnavailableSourceMetadataBlocksOpening(int $metadataOffsetSeconds, int $maximumAgeSeconds): void
    {
        [$connection, $account, $link] = $this->scenario(false);
        config(['ctrader.symbol_max_age_seconds' => $maximumAgeSeconds]);
        CTraderSymbol::where('trading_account_id', $account->id)->update(['details_at' => now()->addSeconds($metadataOffsetSeconds)]);
        $broker = new CrossBrokerFake;
        $broker->positions['7001'] = ['positionId' => 7001, 'positionStatus' => 1, 'tradeData' => ['symbolId' => 1, 'volume' => 1000000,
            'tradeSide' => 1, 'openTimestamp' => now()->subSecond()->getTimestampMs()]];

        app(DemoCopier::class)->cycle($connection, $broker, 'fake', 'cross-test-lease');

        $this->assertDatabaseHas('terminal_copies', ['status' => 'ignored']);
        $this->assertDatabaseMissing('terminal_commands', ['kind' => 'open']);
        $this->assertNull(DB::transaction(fn () => app(TerminalDelivery::class)->claim($link)));
        $this->assertSame(0, $broker->opens);
        $this->assertSame(0, BillingUsagePeriod::count());
    }

    public function test_master_increments_queue_a_separate_rounded_terminal_opening(): void
    {
        [$connection, $account, $link] = $this->scenario(false);
        $broker = new CrossBrokerFake;
        $broker->positions['7001'] = ['positionId' => 7001, 'positionStatus' => 1, 'tradeData' => ['symbolId' => 1, 'volume' => 1000000,
            'tradeSide' => 1, 'openTimestamp' => now()->subSecond()->getTimestampMs()]];
        app(DemoCopier::class)->cycle($connection, $broker, 'fake', 'cross-test-lease');
        $broker->positions['7001']['tradeData']['volume'] = 1500000;
        app(DemoCopier::class)->cycle($connection, $broker, 'fake', 'cross-test-lease');
        $this->assertDatabaseCount('terminal_copies', 2);
        $this->assertDatabaseHas('terminal_commands', ['requested_volume_micros' => 20000, 'kind' => 'open']);
        $this->assertDatabaseHas('terminal_copies', ['source_position_ref' => '7001', 'source_initial_volume_micros' => 100000]);
    }

    public function test_netting_master_increases_consume_quota_per_tranche_and_reductions_work_during_pause(): void
    {
        [$connection, , $link] = $this->scenario(true);
        $link->account->update(['account_type' => 'NETTED']);
        $source = $this->position();
        $link->snapshot->update(['source_positions' => app(PositionSlices::class)->expand($link->trading_account_id, [$source], false)]);
        $broker = new CrossBrokerFake;
        app(DemoCopier::class)->cycle($connection, $broker, 'fake', 'cross-test-lease');
        $source['volume_micros'] = 200000;
        $link->snapshot->update(['positions' => [$source], 'source_positions' => app(PositionSlices::class)->expand($link->trading_account_id, [$source], false)]);
        app(DemoCopier::class)->cycle($connection, $broker, 'fake', 'cross-test-lease');
        $this->assertSame(2, $broker->opens);
        $this->assertCount(2, $broker->positions);
        $this->assertSame(2, BillingUsagePeriod::sole()->consumed_count);
        User::whereKey($connection->user_id)->update(['copy_paused' => true]);
        $source['volume_micros'] = 100000;
        $link->snapshot->update(['positions' => [$source], 'source_positions' => app(PositionSlices::class)->expand($link->trading_account_id, [$source], false)]);
        app(DemoCopier::class)->cycle($connection, $broker, 'fake', 'cross-test-lease');
        $this->assertCount(1, $broker->positions);
        $this->assertArrayHasKey('9001', $broker->positions);
        $this->assertSame(2, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_netting_reversal_closes_previous_side_before_opening_the_new_slice(): void
    {
        [$connection, $account, $link] = $this->scenario(true);
        $link->account->update(['account_type' => 'NETTED']);
        $account->update(['max_open_positions' => 1]);
        $source = $this->position();
        $link->snapshot->update(['source_positions' => app(PositionSlices::class)->expand($link->trading_account_id, [$source], false)]);
        $broker = new CrossBrokerFake;
        app(DemoCopier::class)->cycle($connection, $broker, 'fake', 'cross-test-lease');
        $source['side'] = 'sell';
        $link->snapshot->update(['positions' => [$source], 'source_positions' => app(PositionSlices::class)->expand($link->trading_account_id, [$source], false)]);
        app(DemoCopier::class)->cycle($connection, $broker, 'fake', 'cross-test-lease');
        $this->assertSame(['open', 'close', 'open'], $broker->operations);
        $this->assertCount(1, $broker->positions);
        $this->assertSame(2, $broker->positions['9002']['tradeData']['tradeSide']);
        $this->assertSame(2, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_rejected_close_defers_a_netting_reversal_without_opening_the_opposite_side(): void
    {
        [$connection, , $link] = $this->scenario(true);
        $link->account->update(['account_type' => 'NETTED']);
        $source = $this->position();
        $link->snapshot->update(['source_positions' => app(PositionSlices::class)->expand($link->trading_account_id, [$source], false)]);
        $broker = new CrossBrokerFake;
        app(DemoCopier::class)->cycle($connection, $broker, 'fake', 'cross-test-lease');
        $source['side'] = 'sell';
        $broker->rejectClose = true;
        $link->snapshot->update(['positions' => [$source], 'source_positions' => app(PositionSlices::class)->expand($link->trading_account_id, [$source], false)]);
        app(DemoCopier::class)->cycle($connection, $broker, 'fake', 'cross-test-lease');
        $this->assertSame(1, $broker->opens);
        $this->assertCount(1, $broker->positions);
        $this->assertSame(1, $broker->positions['9001']['tradeData']['tradeSide']);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertDatabaseCount('ctrader_copies', 1);
    }
}

class CrossBrokerFake implements DemoClientContract
{
    public array $positions = [];

    public int $opens = 0;

    public array $operations = [];

    public bool $rejectClose = false;

    public function connect(): void {}

    public function close(): void {}

    public function drain(): void {}

    public function waitForEvents(float $timeoutSeconds): array
    {
        return [];
    }

    public function request(int $type, array $payload, int $expectedType, ?string $messageId = null): array
    {
        if ($type === 2102) {
            return ['ctidTraderAccountId' => $payload['ctidTraderAccountId']];
        }
        if ($type === 2124) {
            return ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'position' => array_values($this->positions), 'order' => []];
        }
        if ($type === 2106) {
            $this->operations[] = 'open';
            $this->opens++;
            $positionId = 9000 + $this->opens;
            $position = ['positionId' => $positionId, 'positionStatus' => 1, 'tradeData' => ['symbolId' => $payload['symbolId'], 'volume' => $payload['volume'],
                'tradeSide' => $payload['tradeSide'], 'label' => $payload['label'], 'openTimestamp' => now()->getTimestampMs()]];
            $this->positions[(string) $positionId] = $position;
        } elseif ($type === 2111) {
            $this->operations[] = 'close';
            if ($this->rejectClose) {
                throw new ProtocolException('MARKET_CLOSED');
            }
            $position = $this->positions[(string) $payload['positionId']];
            $position['tradeData']['volume'] -= $payload['volume'];
            $position['positionStatus'] = 2;
            unset($this->positions[(string) $payload['positionId']]);
        } else {
            throw new \RuntimeException('Unexpected cross-platform protocol request '.$type);
        }

        return ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'executionType' => 3, 'position' => $position, 'order' => ['orderId' => 123]];
    }
}
