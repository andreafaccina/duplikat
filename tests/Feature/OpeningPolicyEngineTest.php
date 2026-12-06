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
use App\Trading\OpeningPolicy;
use App\Trading\PaperAdapter;
use App\Trading\Terminal\TerminalCoordinator;
use App\Trading\Terminal\TerminalDelivery;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class OpeningPolicyEngineTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('utcBoundaries')]
    public function test_schedule_uses_the_current_utc_weekday_and_half_open_minute_intervals(string $instant, int $day, int $start, int $end, ?string $reason): void
    {
        $this->travelTo(CarbonImmutable::parse($instant));
        $rule = new CopyRule(['opening_policy' => ['sides' => ['buy', 'sell'], 'windows' => [
            ['day' => $day, 'start_minute' => $start, 'end_minute' => $end],
        ]]]);

        $this->assertSame($reason, app(OpeningPolicy::class)->rejection($rule, 'buy'));
    }

    public static function utcBoundaries(): array
    {
        return [
            'before_start' => ['2026-12-05T09:59:59Z', 6, 600, 660, 'outside_trading_schedule'],
            'start_included' => ['2026-12-05T10:00:00Z', 6, 600, 660, null],
            'last_second' => ['2026-12-05T10:59:59Z', 6, 600, 660, null],
            'end_excluded' => ['2026-12-05T11:00:00Z', 6, 600, 660, 'outside_trading_schedule'],
            'sunday_end' => ['2026-12-06T23:59:59Z', 7, 1380, 1440, null],
            'monday_start' => ['2026-12-07T00:00:00Z', 1, 0, 60, null],
            'previous_weekday' => ['2026-12-07T00:00:00Z', 7, 0, 1440, 'outside_trading_schedule'],
            'utc_not_input_timezone' => ['2026-12-06T00:30:00+02:00', 6, 1320, 1440, null],
            'utc_not_input_hour' => ['2026-12-05T10:30:00+02:00', 6, 600, 660, 'outside_trading_schedule'],
        ];
    }

    public function test_legacy_null_policy_keeps_openings_and_a_sell_filter_excludes_only_buys(): void
    {
        [$owner, $master, $rule] = $this->paperScenario();
        $legacy = $this->paperExecution($owner, $master, 'legacy');
        $this->process($legacy);
        $this->assertNull($rule->fresh()->opening_policy);
        $this->assertSame('simulated', $legacy->fresh()->status);
        $rule->update(['opening_policy' => ['sides' => ['sell'], 'windows' => null]]);

        $buy = $this->paperExecution($owner, $master, 'filtered_buy');
        $sell = $this->paperExecution($owner, $master, 'accepted_sell', 'open', 'sell');
        $this->process($buy);
        $this->process($sell);

        $this->assertSame('direction_filtered', $buy->fresh()->reason);
        $this->assertSame('rejected', $buy->fresh()->status);
        $this->assertSame('simulated', $sell->fresh()->status);
        $this->assertSame(2, BillingUsagePeriod::sole()->consumed_count);
        $this->assertDatabaseCount('paper_positions', 2);
    }

    public function test_paper_rechecks_the_current_policy_after_enqueue_and_does_not_catch_up_after_it_is_removed(): void
    {
        [$owner, $master, $rule] = $this->paperScenario();
        $execution = $this->paperExecution($owner, $master, 'closed_window');
        $rule->update(['opening_policy' => $this->closedPolicy()]);

        $this->process($execution);
        $rule->update(['opening_policy' => null]);
        $this->process($execution);

        $this->assertSame('rejected', $execution->fresh()->status);
        $this->assertSame('outside_trading_schedule', $execution->fresh()->reason);
        $this->assertDatabaseCount('billing_usages', 0);
        $this->assertDatabaseCount('paper_positions', 0);
    }

    #[DataProvider('malformedStoredPolicies')]
    public function test_malformed_stored_policies_fail_closed_without_quota(string $raw): void
    {
        [$owner, $master, $rule] = $this->paperScenario();
        DB::table('copy_rules')->where('id', $rule->id)->update(['opening_policy' => $raw]);
        $execution = $this->paperExecution($owner, $master, 'malformed_policy');

        $this->process($execution);

        $this->assertSame('opening_policy_invalid', $execution->fresh()->reason);
        $this->assertSame('rejected', $execution->fresh()->status);
        $this->assertDatabaseCount('billing_usages', 0);
        $this->assertDatabaseCount('paper_positions', 0);
    }

    public static function malformedStoredPolicies(): array
    {
        return [
            'json_scalar' => ['"unrestricted"'],
            'json_null_is_not_sql_null' => ['null'],
            'missing_window_field' => ['{"sides":["buy"]}'],
            'overlapping_windows' => ['{"sides":["buy"],"windows":[{"day":6,"start_minute":600,"end_minute":660},{"day":6,"start_minute":650,"end_minute":700}]}'],
            'string_minute' => ['{"sides":["buy"],"windows":[{"day":6,"start_minute":"600","end_minute":660}]}'],
        ];
    }

    public function test_paper_recovery_uses_the_current_policy_and_closes_ignore_even_invalid_restrictions(): void
    {
        [$owner, $master, $rule] = $this->paperScenario();
        $open = $this->paperExecution($owner, $master, 'original');
        $this->process($open);
        $failed = $this->paperExecution($owner, $master, 'recoverable');
        (new ProcessCopyExecution($failed->id))->failed(null);
        app(PaperExecutionRecovery::class)->retry($owner->id, $failed->id, 1);
        $rule->update(['opening_policy' => []]);
        $close = $this->paperExecution($owner, $master, 'original', 'close');

        (new ProcessCopyExecution($failed->id, 2))->handle(app(PaperAdapter::class));
        $this->process($close);

        $this->assertSame('opening_policy_invalid', $failed->fresh()->reason);
        $this->assertSame('simulated', $close->fresh()->status);
        $this->assertSame('closed', PaperPosition::sole()->status);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_terminal_schedule_rejection_is_persistent_and_never_reserves_quota(): void
    {
        [$owner, , , $rule] = $this->terminalScenario();
        $rule->update(['opening_policy' => $this->closedPolicy()]);

        $this->reconcile($owner);
        $rule->update(['opening_policy' => null]);
        $this->reconcile($owner);

        $this->assertDatabaseCount('terminal_commands', 0);
        $this->assertSame('ignored', TerminalCopy::sole()->status);
        $this->assertSame('outside_trading_schedule', AuditEntry::sole()->context['reason']);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    #[DataProvider('terminalPlanningPolicies')]
    public function test_terminal_planning_applies_direction_and_invalid_policy_guards(array $policy, string $reason): void
    {
        [$owner, , , $rule] = $this->terminalScenario();
        $rule->update(['opening_policy' => $policy]);

        $this->reconcile($owner);

        $this->assertSame('ignored', TerminalCopy::sole()->status);
        $this->assertSame($reason, AuditEntry::sole()->context['reason']);
        $this->assertDatabaseCount('terminal_commands', 0);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public static function terminalPlanningPolicies(): array
    {
        return ['direction' => [['sides' => ['sell'], 'windows' => null], 'direction_filtered'], 'invalid' => [[], 'opening_policy_invalid']];
    }

    #[DataProvider('terminalDispatchChanges')]
    public function test_terminal_dispatch_rechecks_current_time_and_fresh_policy(string $change, string $reason): void
    {
        [$owner, , $follower, $rule] = $this->terminalScenario();
        $rule->update(['opening_policy' => ['sides' => ['buy'], 'windows' => [['day' => 6, 'start_minute' => 600, 'end_minute' => 601]]]]);
        $this->travelTo(CarbonImmutable::parse('2026-12-05T10:00:59Z'));
        $follower->update(['last_seen_at' => now(), 'lease_expires_at' => now()->addSeconds(15)]);
        $follower->snapshot->update(['observed_at' => now()]);
        $master = TerminalLink::where('trading_account_id', $rule->master_account_id)->firstOrFail();
        $master->update(['last_seen_at' => now()]);
        $master->snapshot->update(['observed_at' => now(), 'positions' => [$this->terminalSource()]]);
        $this->reconcile($owner);
        $queued = TerminalCommand::sole();
        if ($change === 'clock') {
            $this->travelTo(CarbonImmutable::parse('2026-12-05T10:01:00Z'));
        } elseif ($change === 'side') {
            $rule->update(['opening_policy' => ['sides' => ['sell'], 'windows' => null]]);
        } else {
            $rule->update(['opening_policy' => []]);
        }

        $this->assertNull($this->claim($follower));

        $this->assertSame('cancelled', $queued->fresh()->status);
        $this->assertSame($reason, $queued->fresh()->error_code);
        $this->assertNull($queued->fresh()->dispatched_at_ms);
        $this->assertSame('ignored', TerminalCopy::sole()->status);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public static function terminalDispatchChanges(): array
    {
        return ['clock_crosses_end' => ['clock', 'outside_trading_schedule'], 'side_changes' => ['side', 'direction_filtered'], 'invalid_policy' => ['invalid', 'opening_policy_invalid']];
    }

    public function test_terminal_protection_reductions_and_full_close_continue_outside_the_schedule(): void
    {
        [$owner, $master, $follower, $rule] = $this->terminalScenario();
        $this->reconcile($owner);
        $this->claim($follower);
        $opening = TerminalCommand::sole();
        $position = $this->terminalSource(['position_ref' => 'follower-1', 'ticket' => '9001', 'volume_micros' => $opening->requested_volume_micros,
            'magic' => $opening->magic, 'comment' => 'DK:'.substr($opening->command_id, 0, 24)]);
        $follower->snapshot->update(['positions' => [$position]]);
        $this->reconcile($owner);
        $rule->update(['opening_policy' => $this->closedPolicy()]);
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

        $this->assertSame('closed', TerminalCopy::sole()->status);
        $this->assertSame(1, TerminalCommand::where('kind', 'open')->count());
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
    }

    public function test_ctrader_rechecks_fresh_policy_between_observation_and_dispatch(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        $event = 'eloquent.created: '.CTraderCopy::class;
        Event::listen($event, static fn () => CopyRule::whereKey($rule->id)->update(['opening_policy' => ['sides' => ['sell'], 'windows' => null]]));

        try {
            $this->cycle($connection, $broker, $lease);
        } finally {
            Event::forget($event);
        }

        $this->assertSame(0, $broker->opens);
        $this->assertDatabaseCount('ctrader_commands', 0);
        $this->assertDatabaseCount('billing_usages', 0);
        $this->assertSame('direction_filtered', AuditEntry::sole()->context['reason']);
    }

    public function test_ctrader_sell_direction_is_allowed_and_buy_direction_is_filtered(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        $rule->update(['opening_policy' => ['sides' => ['sell'], 'windows' => null]]);
        $broker->positions['101']['7002'] = [...$broker->positions['101']['7001'], 'positionId' => 7002];
        $broker->positions['101']['7002']['tradeData']['tradeSide'] = 2;

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->opens);
        $this->assertDatabaseHas('ctrader_copies', ['master_position_id' => '7001', 'status' => 'ignored']);
        $this->assertDatabaseHas('ctrader_copies', ['master_position_id' => '7002', 'status' => 'open', 'source_side' => 2]);
        $this->assertSame(2, CTraderCommand::sole()->payload['tradeSide']);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_ctrader_rechecks_clock_after_observation_before_dispatch(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        $this->travelTo(CarbonImmutable::parse('2026-12-05T10:00:59Z'));
        $broker->positions['101']['7001']['tradeData']['openTimestamp'] = now()->subSecond()->getTimestampMs();
        $rule->update(['opening_policy' => ['sides' => ['buy'], 'windows' => [['day' => 6, 'start_minute' => 600, 'end_minute' => 601]]]]);
        $this->assertTrue(app(ConnectionLease::class)->acquire($connection->id, $lease));
        $event = 'eloquent.updated: '.CTraderCopy::class;
        Event::listen($event, function (CTraderCopy $copy): void {
            if ($copy->source_broker_symbol_id !== null) {
                $this->travelTo(CarbonImmutable::parse('2026-12-05T10:01:00Z'));
            }
        });

        try {
            $this->cycle($connection, $broker, $lease);
        } finally {
            Event::forget($event);
        }

        $this->assertSame(0, $broker->opens);
        $this->assertDatabaseCount('ctrader_commands', 0);
        $this->assertDatabaseCount('billing_usages', 0);
        $this->assertSame('outside_trading_schedule', AuditEntry::sole()->context['reason']);
    }

    #[DataProvider('ctraderPolicyRejections')]
    public function test_ctrader_ignored_openings_do_not_catch_up_after_the_policy_is_removed(array $policy, string $reason): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        $rule->update(['opening_policy' => $policy]);

        $this->cycle($connection, $broker, $lease);
        $rule->update(['opening_policy' => null]);
        $this->cycle($connection, $broker, $lease);

        $this->assertSame(0, $broker->opens);
        $this->assertSame('ignored', CTraderCopy::sole()->status);
        $this->assertDatabaseCount('billing_usages', 0);
        $this->assertSame($reason, AuditEntry::sole()->context['reason']);
    }

    public static function ctraderPolicyRejections(): array
    {
        return [
            'schedule' => [['sides' => ['buy', 'sell'], 'windows' => [['day' => 1, 'start_minute' => 0, 'end_minute' => 1440]]], 'outside_trading_schedule'],
            'invalid' => [[], 'opening_policy_invalid'],
        ];
    }

    public function test_ctrader_protections_and_closes_continue_with_an_invalid_opening_policy(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        $this->cycle($connection, $broker, $lease);
        $rule->update(['opening_policy' => []]);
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

    public function test_a_ctrader_open_already_sent_can_confirm_after_the_policy_changes(): void
    {
        [$connection, $broker, $lease, $rule] = $this->ctraderScenario();
        $broker->afterSend = fn () => $rule->update(['opening_policy' => $this->closedPolicy()]);

        $this->cycle($connection, $broker, $lease);

        $this->assertSame(1, $broker->opens);
        $this->assertSame('filled', CTraderCommand::sole()->status);
        $this->assertSame('open', CTraderCopy::sole()->status);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_rollback_cannot_silently_remove_configured_opening_restrictions(): void
    {
        [, , $rule] = $this->paperScenario();
        $rule->update(['opening_policy' => $this->closedPolicy()]);
        $migration = require database_path('migrations/2026_12_05_214648_add_opening_policy_to_copy_rules.php');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot remove opening restrictions');
        $migration->down();
    }

    /** @return array{User, TradingAccount, CopyRule} */
    private function paperScenario(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05T10:00:00Z'));
        $owner = User::factory()->create();
        $master = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Master', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'master']);
        $follower = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Follower', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'follower']);
        $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->id, 'follower_account_id' => $follower->id,
            'symbols' => ['EURUSD'], 'multiplier_bps' => 5000]);

        return [$owner, $master, $rule];
    }

    private function paperExecution(User $owner, TradingAccount $master, string $reference, string $kind = 'open', string $side = 'buy'): CopyExecution
    {
        [$event] = app(EventIngestor::class)->ingest($owner->id, ['event_id' => (string) Str::uuid(), 'master_account_id' => $master->id,
            'position_ref' => $reference, 'kind' => $kind, 'symbol' => 'EURUSD', 'side' => $side, 'volume_micros' => 100000]);

        return CopyExecution::where('trade_event_id', $event->id)->sole();
    }

    private function process(CopyExecution $execution): void
    {
        (new ProcessCopyExecution($execution->id))->handle(app(PaperAdapter::class));
    }

    private function closedPolicy(): array
    {
        return ['sides' => ['buy', 'sell'], 'windows' => [['day' => 1, 'start_minute' => 0, 'end_minute' => 1440]]];
    }

    /** @return array{User, TerminalLink, TerminalLink, CopyRule} */
    private function terminalScenario(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05T10:00:00Z'));
        $owner = User::factory()->create();
        $master = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
        $follower = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $master->id, 'positions' => [$this->terminalSource()]]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $follower->id]);
        $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->trading_account_id, 'follower_account_id' => $follower->trading_account_id,
            'symbols' => ['EURUSD'], 'multiplier_bps' => 5000, 'created_at' => now()->subSeconds(5)]);

        return [$owner, $master, $follower, $rule];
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

    /** @return array{CTraderConnection, OpeningPolicyBrokerFake, string, CopyRule} */
    private function ctraderScenario(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05T10:00:00Z'));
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
        $broker = new OpeningPolicyBrokerFake;
        $broker->positions['101']['7001'] = ['positionId' => 7001, 'positionStatus' => 1,
            'tradeData' => ['symbolId' => 1, 'tradeSide' => 1, 'volume' => 1000000, 'openTimestamp' => now()->subSecond()->getTimestampMs()]];
        $lease = (string) Str::uuid();
        $this->assertTrue(app(ConnectionLease::class)->acquire($connection->id, $lease));

        return [$connection, $broker, $lease, $rule];
    }

    private function cycle(CTraderConnection $connection, OpeningPolicyBrokerFake $broker, string $lease): void
    {
        app(DemoCopier::class)->cycle($connection, $broker, 'fake-token', $lease);
    }
}

class OpeningPolicyBrokerFake implements DemoClientContract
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
            throw new RuntimeException('Unexpected opening policy test request: '.$type);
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
