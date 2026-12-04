<?php

namespace Tests\Feature;

use App\Models\BillingUsagePeriod;
use App\Models\CopyRule;
use App\Models\CTraderCommand;
use App\Models\CTraderConnection;
use App\Models\CTraderSymbol;
use App\Models\TradingAccount;
use App\Models\User;
use App\Trading\CTrader\AmbiguousResult;
use App\Trading\CTrader\ConnectionLease;
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\DemoCopier;
use App\Trading\CTrader\ProtocolException;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CTraderCommandTimingTest extends TestCase
{
    use RefreshDatabase;

    public function test_direct_confirmation_records_server_preparation_and_response_in_milliseconds(): void
    {
        [$connection, $broker, $lease] = $this->scenario();
        $start = now()->getTimestampMs();
        $event = 'eloquent.retrieved: '.User::class;
        Event::listen($event, function () use ($event): void {
            Event::forget($event);
            $this->travel(25)->milliseconds();
        });
        $broker->onMutation = fn () => $this->travel(175)->milliseconds();

        try {
            $this->cycle($connection, $broker, $lease);
        } finally {
            Event::forget($event);
        }

        $command = CTraderCommand::sole();
        $this->assertSame($start, $command->queued_at_ms);
        $this->assertSame($start + 25, $command->dispatched_at_ms);
        $this->assertSame($start + 200, $command->confirmed_at_ms);
        $this->assertSame('filled', $command->status);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame(5, $broker->requests);
    }

    public function test_lost_reply_is_confirmed_only_when_a_later_snapshot_proves_the_fill(): void
    {
        [$connection, $broker, $lease] = $this->scenario();
        $start = now()->getTimestampMs();
        $broker->openingResult = 'lost_after';
        $broker->onMutation = fn () => $this->travel(90)->milliseconds();

        $this->loseOpeningReply($connection, $broker, $lease);

        $command = CTraderCommand::sole();
        $this->assertNull($command->confirmed_at_ms);
        $this->assertSame($start, $command->queued_at_ms);
        $this->assertSame($start, $command->dispatched_at_ms);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
        $this->travel(410)->milliseconds();

        $this->cycle($connection, $broker, $lease);

        $this->assertSame($start + 500, $command->fresh()->confirmed_at_ms);
        $this->assertSame('filled', $command->fresh()->status);
        $this->assertSame(1, $broker->opens);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
    }

    public function test_partial_uncertain_fill_waits_for_terminal_evidence_before_recording_confirmation(): void
    {
        [$connection, $broker, $lease] = $this->scenario();
        $start = now()->getTimestampMs();
        $broker->openingResult = 'partial';
        $this->loseOpeningReply($connection, $broker, $lease);
        $this->travel(100)->milliseconds();

        $this->cycle($connection, $broker, $lease);

        $command = CTraderCommand::sole();
        $this->assertSame('unknown', $command->status);
        $this->assertNull($command->confirmed_at_ms);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
        $broker->positions['102']['9001']['tradeData']['volume'] = 500000;
        $this->travel(200)->milliseconds();

        $this->cycle($connection, $broker, $lease);

        $this->assertSame($start + 300, $command->fresh()->confirmed_at_ms);
        $this->assertSame('filled', $command->fresh()->status);
        $this->assertSame(1, $broker->opens);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_lost_lease_cannot_record_confirmation_before_the_new_owner_reconciles(): void
    {
        [$connection, $broker, $lease] = $this->scenario();
        $start = now()->getTimestampMs();
        $replacement = (string) Str::uuid();
        $broker->onMutation = fn () => $connection->update(['lease_owner' => $replacement]);

        try {
            $this->cycle($connection, $broker, $lease);
            $this->fail('The previous worker must stop after losing its lease.');
        } catch (RuntimeException $exception) {
            $this->assertSame('ctrader_worker_lease_lost', $exception->getMessage());
        }

        $command = CTraderCommand::sole();
        $this->assertSame('unknown', $command->status);
        $this->assertNull($command->confirmed_at_ms);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
        $this->travel(250)->milliseconds();

        $this->cycle($connection, $broker, $replacement);

        $this->assertSame($start + 250, $command->fresh()->confirmed_at_ms);
        $this->assertSame(1, $broker->opens);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_replayed_cycles_keep_the_first_confirmation_and_original_send_timestamps(): void
    {
        [$connection, $broker, $lease] = $this->scenario();
        $start = now()->getTimestampMs();
        $broker->onMutation = fn () => $this->travel(75)->milliseconds();
        $this->cycle($connection, $broker, $lease);
        $this->travel(1)->seconds();

        $this->cycle($connection, $broker, $lease);

        $command = CTraderCommand::sole();
        $this->assertSame($start, $command->queued_at_ms);
        $this->assertSame($start, $command->dispatched_at_ms);
        $this->assertSame($start + 75, $command->confirmed_at_ms);
        $this->assertSame(1, $broker->opens);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_late_old_worker_response_preserves_the_new_owners_first_confirmation(): void
    {
        [$connection, $broker, $lease] = $this->scenario();
        $start = now()->getTimestampMs();
        $replacement = (string) Str::uuid();
        $broker->onMutation = function () use ($connection, $broker, $replacement): void {
            $broker->onMutation = null;
            $connection->update(['lease_owner' => $replacement]);
            $this->travel(100)->milliseconds();
            $this->cycle($connection, $broker, $replacement);
            $this->travel(200)->milliseconds();
        };

        try {
            $this->cycle($connection, $broker, $lease);
            $this->fail('The old worker must stop after the replacement has completed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('ctrader_worker_lease_lost', $exception->getMessage());
        }

        $command = CTraderCommand::sole();
        $this->assertSame('filled', $command->status);
        $this->assertSame($start + 100, $command->confirmed_at_ms);
        $this->assertSame(1, $broker->opens);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
    }

    #[DataProvider('unconfirmedOutcomes')]
    public function test_unverified_or_rejected_results_do_not_record_confirmation(string $outcome, string $status, int $reserved): void
    {
        [$connection, $broker, $lease] = $this->scenario();
        $broker->openingResult = $outcome;

        try {
            $this->cycle($connection, $broker, $lease);
        } catch (AmbiguousResult) {
            $this->assertNotSame('rejected', $status);
        }

        $command = CTraderCommand::sole();
        $this->assertSame($status, $command->status);
        $this->assertNotNull($command->queued_at_ms);
        $this->assertNotNull($command->dispatched_at_ms);
        $this->assertNull($command->confirmed_at_ms);
        $this->assertSame($reserved, BillingUsagePeriod::sole()->reserved_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame(1, $broker->opens);
    }

    public static function unconfirmedOutcomes(): array
    {
        return [
            'no_execution_proof' => ['lost_before', 'unknown', 1],
            'incorrect_instrument' => ['mismatch', 'unknown', 1],
            'known_refusal' => ['rejected', 'rejected', 0],
        ];
    }

    public function test_reconciled_legacy_command_does_not_invent_preparation_or_dispatch_timestamps(): void
    {
        [$connection, $broker, $lease] = $this->scenario();
        $broker->openingResult = 'lost_after';
        $this->loseOpeningReply($connection, $broker, $lease);
        $command = CTraderCommand::sole();
        $command->update(['queued_at_ms' => null, 'dispatched_at_ms' => null]);
        $this->travel(500)->milliseconds();

        $this->cycle($connection, $broker, $lease);

        $command->refresh();
        $this->assertNull($command->queued_at_ms);
        $this->assertNull($command->dispatched_at_ms);
        $this->assertSame(now()->getTimestampMs(), $command->confirmed_at_ms);
        $this->assertSame('filled', $command->status);
        $this->assertSame(1, $broker->opens);
    }

    private function scenario(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00.123Z'));
        $connection = CTraderConnection::factory()->create();
        $accounts = [];
        foreach (['101', '102'] as $brokerId) {
            $accounts[] = TradingAccount::create([
                'user_id' => $connection->user_id, 'ctrader_connection_id' => $connection->id,
                'name' => 'Timing '.$brokerId, 'login' => $brokerId, 'broker_account_id' => $brokerId,
                'platform' => 'ctrader', 'mode' => 'ctrader_demo', 'broker' => 'cTrader demo', 'account_type' => 'HEDGED',
            ]);
        }
        [$master, $follower] = $accounts;
        foreach ($accounts as $account) {
            CTraderSymbol::factory()->create(['trading_account_id' => $account->id]);
        }
        CopyRule::create([
            'user_id' => $connection->user_id, 'master_account_id' => $master->id, 'follower_account_id' => $follower->id,
            'multiplier_bps' => 5000, 'symbols' => ['EURUSD'], 'created_at' => now()->subSeconds(5),
        ]);
        $broker = new CTraderTimingBrokerFake;
        $broker->positions['101']['7001'] = [
            'positionId' => 7001, 'positionStatus' => 1,
            'tradeData' => ['symbolId' => 1, 'volume' => 1000000, 'tradeSide' => 1, 'openTimestamp' => now()->subSecond()->getTimestampMs()],
        ];
        $lease = (string) Str::uuid();
        $this->assertTrue(app(ConnectionLease::class)->acquire($connection->id, $lease));

        return [$connection, $broker, $lease];
    }

    private function cycle(CTraderConnection $connection, CTraderTimingBrokerFake $broker, string $lease): void
    {
        app(DemoCopier::class)->cycle($connection, $broker, 'fake-token', $lease);
    }

    private function loseOpeningReply(CTraderConnection $connection, CTraderTimingBrokerFake $broker, string $lease): void
    {
        try {
            $this->cycle($connection, $broker, $lease);
            $this->fail('An uncertain opening must be reconciled before confirmation.');
        } catch (AmbiguousResult) {
            $this->assertSame('unknown', CTraderCommand::sole()->status);
        }
    }
}

class CTraderTimingBrokerFake implements DemoClientContract
{
    public array $positions = ['101' => [], '102' => []];

    public int $requests = 0;

    public int $opens = 0;

    public string $openingResult = 'filled';

    public ?Closure $onMutation = null;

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
            return ['ctidTraderAccountId' => $payload['ctidTraderAccountId']];
        }
        if ($type === 2124) {
            return ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'position' => array_values($this->positions[$accountId]), 'order' => []];
        }
        if ($type === 2183) {
            return ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'order' => [[
                'clientOrderId' => CTraderCommand::sole()->command_id, 'positionId' => 9001, 'orderId' => 8001,
                'orderStatus' => 1, 'tradeData' => ['symbolId' => 1, 'tradeSide' => 1],
            ]]];
        }
        if ($type !== 2106) {
            throw new RuntimeException('Unexpected timing test request: '.$type);
        }
        $this->opens++;
        if ($this->openingResult === 'rejected') {
            throw new ProtocolException('INSUFFICIENT_MARGIN');
        }
        if ($this->openingResult === 'lost_before') {
            throw new AmbiguousResult($messageId);
        }
        $position = [
            'positionId' => 9001, 'positionStatus' => 1,
            'tradeData' => ['symbolId' => $payload['symbolId'], 'tradeSide' => $payload['tradeSide'],
                'volume' => $this->openingResult === 'partial' ? 200000 : $payload['volume'], 'label' => $payload['label']],
        ];
        $this->positions[$accountId]['9001'] = $position;
        ($this->onMutation)?->__invoke();
        if (in_array($this->openingResult, ['lost_after', 'partial'], true)) {
            throw new AmbiguousResult($messageId);
        }
        if ($this->openingResult === 'mismatch') {
            $position['tradeData']['symbolId'] = 2;
        }

        return ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'position' => $position, 'order' => ['orderId' => 8001]];
    }
}
