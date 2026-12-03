<?php

namespace Tests\Feature;

use App\Models\BillingPlan;
use App\Models\BillingUsagePeriod;
use App\Models\CopyRule;
use App\Models\CTraderCommand;
use App\Models\CTraderConnection;
use App\Models\CTraderCopy;
use App\Models\CTraderSymbol;
use App\Models\TradingAccount;
use App\Models\User;
use App\Trading\CTrader\AmbiguousResult;
use App\Trading\CTrader\ConnectionLease;
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\DemoClientFactory;
use App\Trading\CTrader\DemoCopier;
use App\Trading\CTrader\ProtocolException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class CTraderCopierTest extends TestCase
{
    use RefreshDatabase;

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
        foreach ($accounts as $account) {
            CTraderSymbol::factory()->create(['trading_account_id' => $account->id]);
        }
        $rule = CopyRule::create([
            'user_id' => $connection->user_id, 'master_account_id' => $master->id, 'follower_account_id' => $follower->id,
            'multiplier_bps' => 5000, 'symbols' => ['EURUSD'], 'created_at' => now()->subSeconds(5),
        ]);
        $broker = new DemoBrokerFake;
        $broker->positions['101']['7001'] = [
            'positionId' => 7001, 'positionStatus' => 1,
            'tradeData' => ['symbolId' => 1, 'volume' => 1000000, 'tradeSide' => 1, 'openTimestamp' => now()->subSecond()->getTimestampMs()],
        ];
        $lease = (string) Str::uuid();
        $this->assertTrue(app(ConnectionLease::class)->acquire($connection->id, $lease));

        return [$connection, $master, $follower, $rule, $broker, $lease];
    }

    private function cycle(CTraderConnection $connection, DemoBrokerFake $broker, string $lease): void
    {
        app(DemoCopier::class)->cycle($connection, $broker, 'fake-token', $lease);
    }

    public function test_new_demo_position_is_copied_once_with_broker_lot_conversion_and_sltp(): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        $broker->positions['101']['7001']['stopLoss'] = 1.05;
        $broker->positions['101']['7001']['takeProfit'] = 1.15;

        $this->cycle($connection, $broker, $lease);
        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->opens);
        $this->assertSame(1, $broker->amends);
        $this->assertDatabaseHas('ctrader_copies', ['status' => 'open', 'follower_initial_volume' => 500000, 'follower_volume' => 500000]);
        $this->assertSame(1.05, $broker->positions['102']['9001']['stopLoss']);
        $this->assertDatabaseCount('ctrader_commands', 2);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
    }

    public function test_billing_limits_new_ctrader_openings_without_preventing_full_close(): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        BillingPlan::where('code', 'free')->update(['monthly_trade_limit' => 1]);
        $this->cycle($connection, $broker, $lease);
        $broker->positions['101']['7002'] = [...$broker->positions['101']['7001'], 'positionId' => 7002];

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->opens);
        $this->assertDatabaseHas('ctrader_copies', ['master_position_id' => '7002', 'status' => 'ignored']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'ctrader.copy_ignored']);
        $broker->positions['101'] = [];
        $this->cycle($connection, $broker, $lease);
        $this->assertDatabaseHas('ctrader_commands', ['kind' => 'close', 'status' => 'filled']);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
    }

    public function test_known_ctrader_refusal_releases_quota_before_another_opening(): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        BillingPlan::where('code', 'free')->update(['monthly_trade_limit' => 1]);
        $broker->rejectNextOpening = true;

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->consumed_count);
        $this->assertDatabaseHas('ctrader_commands', ['kind' => 'open', 'status' => 'rejected']);
        $broker->positions['101']['7002'] = [...$broker->positions['101']['7001'], 'positionId' => 7002];
        $this->cycle($connection, $broker, $lease);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_partial_and_full_closes_continue_during_pause_and_disabled_rule(): void
    {
        [$connection, , , $rule, $broker, $lease] = $this->scenario();
        $this->cycle($connection, $broker, $lease);
        User::whereKey($connection->user_id)->update(['copy_paused' => true]);
        $rule->update(['enabled' => false, 'multiplier_bps' => 10000]);
        $broker->positions['101']['7001']['tradeData']['volume'] = 500000;

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(200000, $broker->positions['102']['9001']['tradeData']['volume']);
        $this->assertDatabaseHas('ctrader_commands', ['kind' => 'close', 'requested_volume' => 300000, 'status' => 'filled']);
        unset($broker->positions['101']['7001']);
        $this->cycle($connection, $broker, $lease);
        $this->assertSame([], $broker->positions['102']);
        $this->assertDatabaseHas('ctrader_copies', ['status' => 'closed', 'follower_volume' => 0]);
    }

    public function test_ambiguous_open_recovers_by_broker_label_without_a_duplicate_send(): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        $broker->loseReplyAfterOpening = true;
        try {
            $this->cycle($connection, $broker, $lease);
            $this->fail('Expected ambiguous execution');
        } catch (AmbiguousResult) {
            $this->assertDatabaseHas('ctrader_commands', ['status' => 'unknown']);
            $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
            $this->assertSame(0, BillingUsagePeriod::sole()->consumed_count);
        }

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->opens);
        $this->assertDatabaseCount('ctrader_commands', 1);
        $this->assertDatabaseHas('ctrader_commands', ['status' => 'filled', 'broker_position_id' => '9001']);
        $this->assertDatabaseHas('ctrader_copies', ['status' => 'open', 'follower_position_id' => '9001']);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
    }

    public function test_unknown_open_without_broker_evidence_is_never_retried(): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        $broker->loseReplyBeforeOpening = true;
        try {
            $this->cycle($connection, $broker, $lease);
        } catch (AmbiguousResult) {
        }

        $this->cycle($connection, $broker, $lease);
        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->opens);
        $this->assertDatabaseHas('ctrader_commands', ['status' => 'unknown']);
        $this->assertSame([], $broker->positions['102']);
    }

    public function test_partial_fill_does_not_finalize_an_unknown_open_before_the_remaining_fills(): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        $broker->loseReplyAfterOpening = true;
        try {
            $this->cycle($connection, $broker, $lease);
        } catch (AmbiguousResult) {
        }
        $broker->positions['102']['9001']['tradeData']['volume'] = 200000;

        $this->cycle($connection, $broker, $lease);

        $this->assertDatabaseHas('ctrader_commands', ['status' => 'unknown']);
        $this->assertDatabaseHas('ctrader_copies', ['follower_position_id' => null, 'follower_initial_volume' => 0]);
        $broker->positions['102']['9001']['tradeData']['volume'] = 500000;
        $this->cycle($connection, $broker, $lease);
        $this->assertSame(1, $broker->opens);
        $this->assertDatabaseHas('ctrader_copies', ['status' => 'open', 'follower_initial_volume' => 500000]);
    }

    public function test_unknown_protection_change_does_not_prevent_full_master_close(): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        $this->cycle($connection, $broker, $lease);
        $copy = CTraderCopy::firstOrFail();
        CTraderCommand::create([
            'user_id' => $connection->user_id, 'ctrader_connection_id' => $connection->id, 'ctrader_copy_id' => $copy->id,
            'command_id' => (string) Str::uuid(), 'kind' => 'amend', 'status' => 'unknown',
            'payload' => ['ctidTraderAccountId' => 102, 'positionId' => 9001, 'stopLoss' => 1.05, 'takeProfit' => 1.15], 'sent_at' => now(),
        ]);
        unset($broker->positions['101']['7001']);

        $this->cycle($connection, $broker, $lease);

        $this->assertDatabaseHas('ctrader_commands', ['kind' => 'amend', 'status' => 'superseded']);
        $this->assertDatabaseHas('ctrader_copies', ['status' => 'closed']);
    }

    public function test_worker_crash_before_command_creation_can_resume_a_fresh_observation(): void
    {
        [$connection, , , $rule, $broker, $lease] = $this->scenario();
        CTraderCopy::factory()->create(['user_id' => $connection->user_id, 'copy_rule_id' => $rule->id, 'master_position_id' => '7001']);

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->opens);
        $this->assertDatabaseCount('ctrader_copies', 1);
        $this->assertDatabaseHas('ctrader_commands', ['status' => 'filled']);
    }

    public function test_master_order_with_remaining_pending_fills_is_not_copied_prematurely(): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        $broker->orders['101'] = [['positionId' => 7001, 'orderStatus' => 1]];

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(0, $broker->opens);
        $this->assertDatabaseCount('ctrader_copies', 0);
        $broker->orders['101'] = [];
        $this->cycle($connection, $broker, $lease);
        $this->assertSame(1, $broker->opens);
    }

    public function test_completion_after_losing_lease_is_reconciled_by_the_new_worker(): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        $replacement = (string) Str::uuid();
        $broker->afterOpen = fn () => CTraderConnection::whereKey($connection->id)->update(['lease_owner' => $replacement]);

        try {
            $this->cycle($connection, $broker, $lease);
            $this->fail('Lost lease must stop old worker');
        } catch (RuntimeException $exception) {
            $this->assertSame('ctrader_worker_lease_lost', $exception->getMessage());
        }

        $this->assertDatabaseHas('ctrader_commands', ['status' => 'unknown', 'error_code' => 'worker_lease_lost_after_send']);
        $this->assertDatabaseHas('ctrader_copies', ['follower_position_id' => null]);
        $this->cycle($connection, $broker, $replacement);
        $this->assertSame(1, $broker->opens);
        $this->assertDatabaseHas('ctrader_commands', ['status' => 'filled']);
    }

    public function test_once_command_runs_the_demo_pipeline_and_releases_its_lease(): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        app(ConnectionLease::class)->release($connection->id, $lease);
        config(['ctrader.client_id' => 'fake-app', 'ctrader.client_secret' => 'fake-secret', 'ctrader.redirect_uri' => 'https://duplikat.test/api/v1/ctrader/callback']);
        $this->mock(DemoClientFactory::class)->shouldReceive('make')->once()->andReturn($broker);

        $this->artisan('ctrader:work', ['connection' => $connection->id, '--once' => true])->assertSuccessful();

        $this->assertSame(1, $broker->opens);
        $this->assertNull($connection->fresh()->lease_owner);
        $this->assertDatabaseHas('ctrader_commands', ['status' => 'filled']);
    }

    public function test_stale_master_positions_are_ignored_and_not_reopened_after_reconnect(): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        $broker->positions['101']['7001']['tradeData']['openTimestamp'] = now()->subMinute()->getTimestampMs();

        $this->cycle($connection, $broker, $lease);
        $this->cycle($connection, $broker, $lease);

        $this->assertSame(0, $broker->opens);
        $this->assertDatabaseHas('ctrader_copies', ['status' => 'ignored']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'ctrader.copy_ignored']);
    }

    public function test_existing_manual_exposure_blocks_an_open_above_account_limit(): void
    {
        [$connection, , $follower, , $broker, $lease] = $this->scenario();
        $follower->update(['max_exposure_micros' => 100000]);
        $broker->positions['102']['8001'] = ['positionId' => 8001, 'tradeData' => ['symbolId' => 1, 'volume' => 1000000, 'tradeSide' => 1]];

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(0, $broker->opens);
        $this->assertDatabaseCount('ctrader_commands', 0);
        $this->assertDatabaseHas('ctrader_copies', ['status' => 'ignored']);
    }

    public function test_manually_closed_follower_position_is_not_reopened(): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        $this->cycle($connection, $broker, $lease);
        $broker->positions['102'] = [];

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->opens);
        $this->assertDatabaseHas('ctrader_copies', ['status' => 'externally_closed']);
    }

    public function test_second_worker_cannot_claim_active_lease_and_revocation_stops_requests(): void
    {
        [$connection, , , , $broker, $lease] = $this->scenario();
        $this->assertFalse(app(ConnectionLease::class)->acquire($connection->id, (string) Str::uuid()));
        $connection->update(['status' => 'revoked']);

        try {
            $this->cycle($connection, $broker, $lease);
            $this->fail('Revoked connection must stop');
        } catch (RuntimeException $exception) {
            $this->assertSame('ctrader_worker_lease_lost', $exception->getMessage());
        }

        $this->assertSame(0, $broker->requests);
        $this->assertDatabaseCount('ctrader_commands', 0);
    }

    public function test_demo_rules_cannot_be_mixed_with_paper_accounts_and_valid_demo_rule_is_accepted(): void
    {
        [$connection, $master, $follower, $rule] = $this->scenario();
        $rule->delete();
        $paper = TradingAccount::create(['user_id' => $connection->user_id, 'name' => 'Paper', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'paper-1'])->refresh();
        $this->actingAs(User::findOrFail($connection->user_id));

        $this->postJson('/api/v1/rules', ['master_account_id' => $master->id, 'follower_account_id' => $paper->id, 'multiplier_bps' => 10000, 'symbols' => ['EURUSD']])->assertUnprocessable();
        $this->postJson('/api/v1/rules', ['master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'multiplier_bps' => 10000, 'symbols' => ['EURUSD']])->assertCreated();
    }
}

class DemoBrokerFake implements DemoClientContract
{
    public array $positions = ['101' => [], '102' => []];

    public array $orders = ['101' => [], '102' => []];

    public int $opens = 0;

    public int $amends = 0;

    public int $requests = 0;

    public bool $loseReplyAfterOpening = false;

    public bool $rejectNextOpening = false;

    public bool $loseReplyBeforeOpening = false;

    public array $orderHistory = [];

    public ?\Closure $afterOpen = null;

    public function connect(): void {}

    public function close(): void {}

    public function drain(): void {}

    public function waitForEvents(float $timeoutSeconds): array
    {
        return [];
    }

    public function request(int $type, array $payload, int $expectedType, ?string $messageId = null): array
    {
        $this->requests++;
        $accountId = (string) $payload['ctidTraderAccountId'];
        if ($type === 2102) {
            return ['ctidTraderAccountId' => (int) $accountId];
        }
        if ($type === 2124) {
            return ['ctidTraderAccountId' => (int) $accountId, 'position' => array_values($this->positions[$accountId]), 'order' => $this->orders[$accountId]];
        }
        if (in_array($type, [2175, 2183], true)) {
            return ['ctidTraderAccountId' => (int) $accountId, 'order' => $this->orderHistory, 'hasMore' => false];
        }
        if ($type === 2106) {
            $this->opens++;
            if ($this->rejectNextOpening) {
                $this->rejectNextOpening = false;
                throw new ProtocolException('NO_MONEY');
            }
            if ($this->loseReplyBeforeOpening) {
                $this->loseReplyBeforeOpening = false;
                throw new AmbiguousResult($messageId);
            }
            $positionId = (string) (9000 + $this->opens);
            $position = ['positionId' => (int) $positionId, 'positionStatus' => 1, 'tradeData' => ['symbolId' => $payload['symbolId'], 'volume' => $payload['volume'], 'tradeSide' => $payload['tradeSide'], 'label' => $payload['label']]];
            $this->positions[$accountId][$positionId] = $position;
            if ($this->afterOpen) {
                ($this->afterOpen)();
            }
            if ($this->loseReplyAfterOpening) {
                $this->loseReplyAfterOpening = false;
                throw new AmbiguousResult($messageId);
            }
        } elseif ($type === 2111) {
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

        return ['ctidTraderAccountId' => (int) $accountId, 'executionType' => $type === 2110 ? 4 : 3, 'position' => $position, 'order' => ['orderId' => 10001]];
    }
}
