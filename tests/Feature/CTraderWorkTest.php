<?php

namespace Tests\Feature;

use App\Console\Commands\CTraderWork;
use App\Models\CopyRule;
use App\Models\CTraderConnection;
use App\Models\CTraderSymbol;
use App\Models\TradingAccount;
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\DemoClientFactory;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

class CTraderWorkTest extends TestCase
{
    use RefreshDatabase;

    public function test_execution_events_wake_the_worker_and_copy_without_a_polling_sleep(): void
    {
        [$connection, $broker, $clock] = $this->scenario();
        $broker->onWait = function (int $number) use ($connection, $broker): array {
            if ($number === 1) {
                $broker->addSourcePosition();

                return [['payloadType' => 2126, 'payload' => ['ctidTraderAccountId' => 101, 'executionType' => 3]]];
            }
            $connection->update(['status' => 'revoked']);

            return [];
        };
        $this->fakeSleepWithRetryLimit();
        $this->mock(DemoClientFactory::class)->shouldReceive('make')->once()->andReturn($broker);

        $this->artisan('ctrader:work', ['connection' => $connection->id, '--reconcile-interval' => 30])->assertFailed();

        $this->assertSame(1, $broker->opens);
        $this->assertSame(0.0, $clock->seconds);
        $this->assertSame([1.0, 1.0], $broker->waitTimeouts);
        $this->assertDatabaseHas('ctrader_commands', ['kind' => 'open', 'status' => 'filled']);
        $this->assertNull($connection->fresh()->lease_owner);
        Sleep::assertNeverSlept();
    }

    public function test_periodic_reconciliation_recovers_changes_if_no_execution_event_arrives(): void
    {
        [$connection, $broker, $clock] = $this->scenario();
        $broker->onWait = function (int $number) use ($connection, $broker, $clock): array {
            if ($number === 1) {
                $broker->addSourcePosition();
                $clock->seconds = 15.0;
            } else {
                $connection->update(['status' => 'revoked']);
            }

            return [];
        };
        config(['ctrader.reconcile_interval_seconds' => 15]);
        $this->fakeSleepWithRetryLimit();
        $this->mock(DemoClientFactory::class)->shouldReceive('make')->once()->andReturn($broker);

        $this->artisan('ctrader:work', ['connection' => $connection->id])->assertFailed();

        $this->assertSame(1, $broker->opens);
        $this->assertSame(4, $broker->snapshots);
        $this->assertDatabaseCount('ctrader_commands', 1);
        Sleep::assertNeverSlept();
    }

    public function test_account_disconnect_reconnects_then_reconciles_instead_of_ignoring_the_event(): void
    {
        [$connection, $first, $clock] = $this->scenario();
        $first->onWait = fn (): array => [['payloadType' => 2164, 'payload' => ['ctidTraderAccountId' => 101]]];
        $second = new WorkerEventBroker;
        $second->addSourcePosition();
        $second->onWait = function () use ($connection): array {
            $connection->update(['status' => 'revoked']);

            return [];
        };
        $this->fakeSleepWithRetryLimit(2);
        $this->mock(DemoClientFactory::class)->shouldReceive('make')->twice()->andReturn($first, $second);

        $this->artisan('ctrader:work', ['connection' => $connection->id])->assertFailed();

        $this->assertSame(1, $first->connections);
        $this->assertSame(1, $second->connections);
        $this->assertTrue($first->closed);
        $this->assertSame(1, $second->opens);
        $this->assertDatabaseHas('ctrader_commands', ['status' => 'filled']);
        $this->assertNull($connection->fresh()->lease_owner);
        Sleep::assertSleptTimes(1);
    }

    private function fakeSleepWithRetryLimit(int $allowedRetries = 0): void
    {
        Sleep::fake();
        $retries = 0;
        Sleep::whenFakingSleep(static function () use (&$retries, $allowedRetries): void {
            if (++$retries > $allowedRetries) {
                throw new RuntimeException('The worker exceeded the expected reconnect attempts before the test event.');
            }
        });
    }

    /** @return array{CTraderConnection, WorkerEventBroker, ClockedCTraderWorker} */
    private function scenario(): array
    {
        $this->freezeTime();
        config(['ctrader.client_id' => 'fake-app', 'ctrader.client_secret' => 'fake-secret', 'ctrader.redirect_uri' => 'https://duplikat.test/api/v1/ctrader/callback']);
        $connection = CTraderConnection::factory()->create();
        $accounts = [];
        foreach (['101', '102'] as $brokerId) {
            $accounts[] = TradingAccount::create([
                'user_id' => $connection->user_id, 'ctrader_connection_id' => $connection->id,
                'name' => 'Demo '.$brokerId, 'login' => $brokerId, 'broker_account_id' => $brokerId,
                'platform' => 'ctrader', 'mode' => 'ctrader_demo', 'broker' => 'cTrader demo', 'account_type' => 'HEDGED',
            ])->refresh();
        }
        foreach ($accounts as $account) {
            CTraderSymbol::factory()->create(['trading_account_id' => $account->id]);
        }
        CopyRule::create([
            'user_id' => $connection->user_id, 'master_account_id' => $accounts[0]->id, 'follower_account_id' => $accounts[1]->id,
            'multiplier_bps' => 5000, 'symbols' => ['EURUSD'], 'created_at' => now()->subSeconds(5),
        ]);
        $command = new ClockedCTraderWorker;
        app(Kernel::class)->registerCommand($command);

        return [$connection, new WorkerEventBroker, $command];
    }
}

class ClockedCTraderWorker extends CTraderWork
{
    public float $seconds = 0;

    protected function monotonicTime(): float
    {
        return $this->seconds;
    }
}

class WorkerEventBroker implements DemoClientContract
{
    public array $positions = ['101' => [], '102' => []];

    public array $waitTimeouts = [];

    public int $opens = 0;

    public int $connections = 0;

    public int $snapshots = 0;

    public bool $closed = false;

    public ?\Closure $onWait = null;

    public function addSourcePosition(): void
    {
        $this->positions['101']['7001'] = [
            'positionId' => 7001, 'positionStatus' => 1,
            'tradeData' => ['symbolId' => 1, 'volume' => 1000000, 'tradeSide' => 1, 'openTimestamp' => now()->subSecond()->getTimestampMs()],
        ];
    }

    public function connect(): void
    {
        $this->connections++;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function drain(): void
    {
        throw new RuntimeException('The worker must wait for events rather than discard them.');
    }

    public function waitForEvents(float $timeoutSeconds): array
    {
        $this->waitTimeouts[] = $timeoutSeconds;

        return ($this->onWait)(count($this->waitTimeouts));
    }

    public function request(int $type, array $payload, int $expectedType, ?string $messageId = null): array
    {
        $accountId = (string) $payload['ctidTraderAccountId'];
        if ($type === 2102) {
            return ['ctidTraderAccountId' => (int) $accountId];
        }
        if ($type === 2124) {
            $this->snapshots++;

            return ['ctidTraderAccountId' => (int) $accountId, 'position' => array_values($this->positions[$accountId]), 'order' => []];
        }
        if ($type === 2106) {
            $this->opens++;
            $position = ['positionId' => 9001, 'positionStatus' => 1, 'tradeData' => ['symbolId' => $payload['symbolId'], 'volume' => $payload['volume'], 'tradeSide' => $payload['tradeSide'], 'label' => $payload['label']]];
            $this->positions[$accountId]['9001'] = $position;

            return ['ctidTraderAccountId' => (int) $accountId, 'executionType' => 3, 'position' => $position, 'order' => ['orderId' => 10001]];
        }

        throw new RuntimeException('Unexpected protocol request '.$type);
    }
}
