<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\BillingUsagePeriod;
use App\Models\CopyRule;
use App\Models\CTraderCommand;
use App\Models\CTraderConnection;
use App\Models\CTraderCopy;
use App\Models\CTraderSymbol;
use App\Models\TerminalCommand;
use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Models\TradingAccount;
use App\Models\User;
use App\Trading\CTrader\ConnectionLease;
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\DemoCopier;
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

class AdministrativeCopyPauseTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrative_hold_prevents_terminal_planning_without_reserving_quota(): void
    {
        [$owner] = $this->terminalScenario();
        $owner->forceFill(['admin_copy_paused' => true])->save();

        $this->reconcile($owner);

        $this->assertDatabaseCount('terminal_commands', 0);
        $this->assertDatabaseCount('billing_usage_periods', 0);
        $this->assertDatabaseHas('terminal_copies', ['status' => 'ignored']);
        $this->assertSame('admin_copy_pause', AuditEntry::sole()->context['reason']);
    }

    #[DataProvider('pauseFlags')]
    public function test_terminal_dispatch_rechecks_both_pause_flags_before_reserving_quota(string $flag, string $reason): void
    {
        [$owner, , $follower] = $this->terminalScenario();
        $this->reconcile($owner);
        $queued = TerminalCommand::sole();
        $owner->forceFill([$flag => true])->save();

        $this->assertNull($this->claim($follower));

        $this->assertSame('cancelled', $queued->fresh()->status);
        $this->assertSame($reason, $queued->fresh()->error_code);
        $this->assertNull($queued->fresh()->dispatched_at_ms);
        $this->assertDatabaseCount('billing_usage_periods', 0);
    }

    public static function pauseFlags(): array
    {
        return ['administrative_hold' => ['admin_copy_paused', 'admin_copy_pause'], 'customer_pause' => ['copy_paused', 'global_pause']];
    }

    public function test_existing_terminal_positions_keep_protection_reductions_and_full_close_during_admin_hold(): void
    {
        [$owner, $master, $follower] = $this->terminalScenario();
        $this->reconcile($owner);
        $this->claim($follower);
        $opening = TerminalCommand::sole();
        $position = $this->terminalSource(['position_ref' => 'follower-1', 'ticket' => '9001', 'volume_micros' => $opening->requested_volume_micros,
            'magic' => $opening->magic, 'comment' => 'DK:'.substr($opening->command_id, 0, 24)]);
        $follower->snapshot->update(['positions' => [$position]]);
        $this->reconcile($owner);
        $owner->forceFill(['admin_copy_paused' => true])->save();
        $master->snapshot->update(['positions' => [$this->terminalSource(['stop_loss' => '1.05000'])]]);

        $this->reconcile($owner);
        $this->assertStringContainsString('|amend|', $this->claim($follower));
        $position['stop_loss'] = '1.05000';
        $follower->snapshot->update(['positions' => [$position]]);
        $this->reconcile($owner);
        $master->snapshot->update(['positions' => [$this->terminalSource(['volume_micros' => 50000, 'stop_loss' => '1.05000'])]]);
        $this->reconcile($owner);
        $this->assertStringContainsString('|close|', $this->claim($follower));
        $position['volume_micros'] = 20000;
        $follower->snapshot->update(['positions' => [$position]]);
        $this->reconcile($owner);
        $master->snapshot->update(['positions' => []]);
        $this->reconcile($owner);
        $this->assertStringContainsString('|close|', $this->claim($follower));
        $follower->snapshot->update(['positions' => []]);
        $this->reconcile($owner);

        $this->assertDatabaseHas('terminal_copies', ['status' => 'closed', 'follower_volume_micros' => 0]);
        $this->assertSame(1, TerminalCommand::where('kind', 'open')->count());
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
    }

    #[DataProvider('holdTiming')]
    public function test_ctrader_checks_admin_hold_before_dispatch_even_if_it_changes_after_observation(bool $afterObservation): void
    {
        [$connection, $broker, $lease] = $this->ctraderScenario();
        $event = 'eloquent.created: '.CTraderCopy::class;
        if ($afterObservation) {
            Event::listen($event, static fn () => User::whereKey($connection->user_id)->update(['admin_copy_paused' => true]));
        } else {
            User::whereKey($connection->user_id)->update(['admin_copy_paused' => true]);
        }

        try {
            $this->cycle($connection, $broker, $lease);
        } finally {
            Event::forget($event);
        }

        $this->assertSame(0, $broker->opens);
        $this->assertDatabaseCount('ctrader_commands', 0);
        $this->assertDatabaseCount('billing_usage_periods', 0);
        $this->assertSame('admin_copy_pause', AuditEntry::sole()->context['reason']);
    }

    public static function holdTiming(): array
    {
        return ['before_observation' => [false], 'between_observe_and_dispatch' => [true]];
    }

    public function test_ctrader_protection_and_closes_remain_available_during_hold(): void
    {
        [$connection, $broker, $lease] = $this->ctraderScenario();
        $this->cycle($connection, $broker, $lease);
        User::whereKey($connection->user_id)->update(['admin_copy_paused' => true]);
        $broker->positions['101']['7001']['stopLoss'] = 1.05;
        $broker->positions['101']['7001']['takeProfit'] = 1.15;

        $this->cycle($connection, $broker, $lease);
        $broker->positions['101']['7001']['tradeData']['volume'] = 500000;
        $this->cycle($connection, $broker, $lease);
        $broker->positions['101'] = [];
        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->opens);
        $this->assertSame(1, $broker->amends);
        $this->assertSame(2, $broker->closes);
        $this->assertSame('closed', CTraderCopy::sole()->status);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
    }

    public function test_ctrader_confirmation_already_dispatched_is_not_cancelled_when_a_hold_arrives(): void
    {
        [$connection, $broker, $lease] = $this->ctraderScenario();
        $broker->afterSend = static fn () => User::whereKey($connection->user_id)->update(['admin_copy_paused' => true]);

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->opens);
        $this->assertSame('filled', CTraderCommand::sole()->status);
        $this->assertSame('open', CTraderCopy::sole()->status);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertTrue(User::findOrFail($connection->user_id)->admin_copy_paused);
    }

    /** @return array{User, TerminalLink, TerminalLink} */
    private function terminalScenario(): array
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $master = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
        $follower = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
        $spec = ['name' => 'EURUSD', 'min_lot_micros' => 10000, 'max_lot_micros' => 100000000, 'lot_step_micros' => 10000, 'contract_size' => '100000', 'digits' => 5];
        TerminalSnapshot::factory()->create(['terminal_link_id' => $master->id, 'symbols' => [$spec], 'positions' => [$this->terminalSource()]]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $follower->id, 'symbols' => [$spec]]);
        CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->trading_account_id, 'follower_account_id' => $follower->trading_account_id,
            'symbols' => ['EURUSD'], 'multiplier_bps' => 5000, 'created_at' => now()->subSeconds(5)]);

        return [$owner, $master, $follower];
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

    /** @return array{CTraderConnection, AdministrativeBrokerFake, string} */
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
        CopyRule::create(['user_id' => $connection->user_id, 'master_account_id' => $accounts[0]->id, 'follower_account_id' => $accounts[1]->id,
            'symbols' => ['EURUSD'], 'multiplier_bps' => 5000, 'created_at' => now()->subSeconds(5)]);
        $broker = new AdministrativeBrokerFake;
        $broker->positions['101']['7001'] = ['positionId' => 7001, 'positionStatus' => 1,
            'tradeData' => ['symbolId' => 1, 'tradeSide' => 1, 'volume' => 1000000, 'openTimestamp' => now()->subSecond()->getTimestampMs()]];
        $lease = (string) Str::uuid();
        $this->assertTrue(app(ConnectionLease::class)->acquire($connection->id, $lease));

        return [$connection, $broker, $lease];
    }

    private function cycle(CTraderConnection $connection, AdministrativeBrokerFake $broker, string $lease): void
    {
        app(DemoCopier::class)->cycle($connection, $broker, 'fake-token', $lease);
    }
}

class AdministrativeBrokerFake implements DemoClientContract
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
            throw new RuntimeException('Unexpected administrative hold test request: '.$type);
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
