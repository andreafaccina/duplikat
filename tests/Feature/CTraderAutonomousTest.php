<?php

namespace Tests\Feature;

use App\Models\CTraderConnection;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\CTraderOAuth;
use App\Trading\CTrader\AsyncDemoClientContract;
use App\Trading\CTrader\ConnectionLease;
use App\Trading\CTrader\ConnectionMaintenance;
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\DemoClientFactory;
use App\Trading\CTrader\WorkerFinancialHistory;
use App\Trading\TradingEnvironment;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CTraderAutonomousTest extends TestCase
{
    use RefreshDatabase;

    public function test_worker_imports_history_in_nonblocking_turns_with_durable_cursor_and_verified_currency(): void
    {
        [$account,$connection,$client] = $this->fixture();
        $worker = app(WorkerFinancialHistory::class);
        for ($turn = 0; $turn < 8; $turn++) {
            $worker->tick($connection, $client, 'fake-access-token', 'owner');
        }
        $this->assertSame([2121, 2112, 2133, 2143], array_column($client->requests, 'type'));
        $this->assertDatabaseHas('financial_deals', ['trading_account_id' => $account->id, 'external_id' => 'deal:1', 'gross_profit' => '12.34000000', 'commission' => '-1.00000000']);
        $this->assertDatabaseHas('financial_sync_windows', ['trading_account_id' => $account->id, 'complete' => true]);
        $this->assertDatabaseHas('ctrader_financial_cursors', ['trading_account_id' => $account->id, 'stage' => 'trader']);
        $this->assertDatabaseCount('financial_deals', 2);
        Http::assertNothingSent();
    }

    public function test_reconnect_resumes_last_committed_stage_and_lost_reads_are_safe_to_repeat(): void
    {
        [$account,$connection,$client] = $this->fixture();
        $worker = app(WorkerFinancialHistory::class);
        for ($turn = 0; $turn < 6; $turn++) {
            $worker->tick($connection, $client, 'fake-access-token', 'owner');
        }
        $this->assertDatabaseHas('ctrader_financial_cursors', ['trading_account_id' => $account->id, 'stage' => 'cashflow']);
        $replacement = $this->app->make(WorkerFinancialHistory::class);
        $next = new AutonomousHistoryClient;
        $replacement->tick($connection, $next, 'fake-access-token', 'owner');
        $replacement->reset($connection->id);
        $next = new AutonomousHistoryClient;
        $replacement->tick($connection, $next, 'fake-access-token', 'owner');
        $replacement->tick($connection, $next, 'fake-access-token', 'owner');
        $this->assertSame([2143], array_column($next->requests, 'type'));
        $this->assertDatabaseCount('financial_deals', 2);
        $this->assertDatabaseHas('financial_sync_windows', ['complete' => true]);
    }

    public function test_currency_mismatch_and_token_rotation_never_certify_incorrect_history(): void
    {
        [$account,$connection,$client] = $this->fixture();
        $worker = app(WorkerFinancialHistory::class);
        $worker->tick($connection, $client, 'fake-access-token', 'owner');
        $connection->update(['access_token' => 'new-token']);
        try {
            $worker->tick($connection, $client, 'fake-access-token', 'owner');
            $this->fail('Stale authorization cannot commit.');
        } catch (RuntimeException $exception) {
            $this->assertSame('ctrader_worker_lease_lost', $exception->getMessage());
        }
        $this->assertDatabaseCount('financial_deals', 0);
        $this->assertDatabaseCount('financial_sync_windows', 0);
    }

    public function test_maintenance_waits_for_owned_worker_lease_and_resumes_after_metadata_refresh(): void
    {
        [$account,$connection] = $this->fixture();
        $maintenance = app(ConnectionMaintenance::class);
        $this->assertSame('requested', $maintenance->request($connection)['state']);
        $oauth = Mockery::mock(CTraderOAuth::class);
        $oauth->shouldReceive('synchronize')->once()->andReturn(['imported' => 1, 'skipped' => []]);
        $this->assertFalse($maintenance->runOne($oauth));
        app(ConnectionLease::class)->release($connection->id, 'owner');
        $this->assertTrue($maintenance->runOne($oauth));
        $this->assertSame('completed', $connection->fresh()->maintenance_state);
    }

    public function test_live_is_default_off_and_connections_for_environments_are_independent(): void
    {
        [$account,$connection] = $this->fixture();
        $live = CTraderConnection::factory()->create(['user_id' => $connection->user_id, 'environment' => 'live']);
        $this->assertFalse(app(TradingEnvironment::class)->enabled('live'));
        $this->assertFalse(app(ConnectionLease::class)->acquire($live->id, 'live-owner'));
        config(['trading.live_enabled' => true]);
        $this->assertTrue(app(ConnectionLease::class)->acquire($live->id, 'live-owner'));
        $this->assertFalse(app(TradingEnvironment::class)->accountAllowed($account, 'live'));
        $account->update(['mode' => 'ctrader_live']);
        $this->assertTrue(app(TradingEnvironment::class)->accountAllowed($account, 'live'));
        config(['trading.live_enabled' => false]);
        $this->assertNull(app(TradingEnvironment::class)->forAccount($account));
    }

    public function test_live_oauth_discovery_uses_the_live_socket_and_imports_only_verified_live_accounts(): void
    {
        [$account,$demo] = $this->fixture();
        config(['trading.live_enabled' => true, 'ctrader.client_id' => 'fake', 'ctrader.client_secret' => 'fake', 'ctrader.redirect_uri' => 'https://app.test/callback']);
        $live = CTraderConnection::factory()->create(['user_id' => $demo->user_id, 'environment' => 'live']);
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('connect')->once();
        $client->shouldReceive('close')->once();
        $client->shouldReceive('request')->andReturnUsing(fn (int $type, array $payload): array => match ($type) {
            2149 => ['permissionScope' => 'SCOPE_TRADE', 'ctidTraderAccount' => [['ctidTraderAccountId' => 100, 'isLive' => true], ['ctidTraderAccountId' => 200, 'isLive' => false]]],
            2102 => ['ctidTraderAccountId' => 100],
            2121 => ['ctidTraderAccountId' => 100, 'trader' => ['ctidTraderAccountId' => 100, 'accessRights' => 'FULL_ACCESS', 'accountType' => 'HEDGED', 'depositAssetId' => 2]],
            2112 => ['ctidTraderAccountId' => 100, 'asset' => [['assetId' => 2, 'name' => 'USD']]],
            2114 => ['ctidTraderAccountId' => 100, 'symbol' => []],
        });
        $factory = Mockery::mock(DemoClientFactory::class);
        $factory->shouldReceive('makeEnvironment')->with('live')->once()->andReturn($client);
        $factory->shouldNotReceive('make');
        $oauth = new CTraderOAuth($factory);
        $result = $oauth->synchronize($live);
        $this->assertSame(1, $result['imported']);
        $this->assertSame('live_or_unverified_environment', $result['skipped'][0]['reason']);
        $this->assertDatabaseHas('trading_accounts', ['ctrader_connection_id' => $live->id, 'mode' => 'ctrader_live', 'broker_account_id' => '100']);
        $this->assertDatabaseHas('trading_accounts', ['id' => $account->id, 'mode' => 'ctrader_demo']);
    }

    public function test_refresh_rotates_shared_environment_tokens_once_without_moving_their_worker_leases(): void
    {
        [$account,$demo] = $this->fixture();
        config(['ctrader.client_id' => 'fake', 'ctrader.client_secret' => 'fake', 'ctrader.redirect_uri' => 'https://app.test/callback']);
        $demo->update(['expires_at' => now()->subMinute()]);
        $live = CTraderConnection::factory()->create(['user_id' => $demo->user_id, 'environment' => 'live', 'expires_at' => now()->subMinute(),
            'lease_owner' => 'live-owner', 'lease_expires_at' => now()->addMinute()]);
        Http::fake(['https://openapi.ctrader.com/apps/token*' => Http::response(['accessToken' => 'new-shared-token', 'refreshToken' => 'new-shared-refresh', 'expiresIn' => 3600])]);
        $oauth = app(CTraderOAuth::class);
        $this->assertSame('new-shared-token', $oauth->accessToken($demo));
        $this->assertSame('new-shared-token', $oauth->accessToken($live));
        Http::assertSentCount(1);
        $this->assertSame('owner', $demo->fresh()->lease_owner);
        $this->assertSame('live-owner', $live->fresh()->lease_owner);
    }

    public function test_dense_history_splits_persisted_windows_and_saturated_milliseconds_remain_incomplete(): void
    {
        [$account,$connection,$client] = $this->fixture();
        $worker = app(WorkerFinancialHistory::class);
        for ($turn = 0; $turn < 4; $turn++) {
            $worker->tick($connection, $client, 'fake-access-token', 'owner');
        }
        $time = CarbonImmutable::parse('2026-12-09T12:00:00Z')->getTimestampMs();
        DB::table('ctrader_financial_cursors')->where('trading_account_id', $account->id)->update(['from_ms' => $time, 'to_ms' => $time, 'windows' => json_encode([[$time, $time]])]);
        $client->hasMore = true;
        for ($turn = 0; $turn < 4; $turn++) {
            $worker->tick($connection, $client, 'fake-access-token', 'owner');
        }
        $this->assertDatabaseHas('financial_sync_windows', ['complete' => false, 'reason' => 'financial_history_saturated']);
        $this->assertDatabaseCount('financial_deals', 2);
    }

    public function test_a_changed_deposit_currency_is_not_mapped_using_the_imported_account_label(): void
    {
        [$account,$connection,$client] = $this->fixture();
        $worker = app(WorkerFinancialHistory::class);
        $client->currency = 'EUR';
        for ($turn = 0; $turn < 4; $turn++) {
            $worker->tick($connection, $client, 'fake-access-token', 'owner');
        }
        $this->assertDatabaseCount('financial_deals', 0);
        $this->assertDatabaseHas('financial_sync_windows', ['complete' => false, 'reason' => 'financial_currency_unverified']);
    }

    public function test_authenticated_endpoints_queue_owned_work_without_contacting_the_broker(): void
    {
        [$account,$connection] = $this->fixture();
        $this->postJson('/api/v1/ctrader/maintenance')->assertUnauthorized();
        $this->postJson('/api/v1/ctrader/financial-sync', ['account_id' => $account->id])->assertUnauthorized();
        $this->actingAs(User::findOrFail($account->user_id));
        $this->postJson('/api/v1/ctrader/maintenance')->assertAccepted()->assertJsonPath('state', 'requested');
        $this->assertSame('owner', $connection->fresh()->lease_owner);
        $this->postJson('/api/v1/ctrader/financial-sync', ['account_id' => $account->id])->assertAccepted()->assertJsonPath('state', 'requested');
        $this->assertDatabaseHas('ctrader_financial_cursors', ['trading_account_id' => $account->id, 'stage' => 'trader']);
        $foreign = CTraderConnection::factory()->create();
        $other = TradingAccount::create(['user_id' => $foreign->user_id, 'name' => 'Other', 'broker' => 'Fake', 'login' => '200', 'platform' => 'ctrader',
            'mode' => 'ctrader_demo', 'currency' => 'USD', 'broker_account_id' => '200', 'ctrader_connection_id' => $foreign->id]);
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/ctrader/financial-sync', ['account_id' => $other->id])->assertNotFound();
        $this->postJson('/api/v1/ctrader/financial-sync', ['account_id' => $account->id, 'from' => '2026-12-01T00:00:00Z', 'to' => '2026-12-03T00:00:00Z'])->assertUnprocessable();
        $this->getJson('/api/v1/ctrader/status?environment=live')->assertOk()->assertJsonPath('live_enabled', false)->assertJsonPath('connection', null);
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/ctrader/maintenance', ['environment' => 'live'])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_refresh_does_not_replace_an_independent_token_or_overwrite_a_concurrent_reauthorization(): void
    {
        [$account,$demo] = $this->fixture();
        config(['ctrader.client_id' => 'fake', 'ctrader.client_secret' => 'fake', 'ctrader.redirect_uri' => 'https://app.test/callback']);
        $demo->update(['expires_at' => now()->subMinute()]);
        $live = CTraderConnection::factory()->create(['user_id' => $demo->user_id, 'environment' => 'live', 'refresh_token' => 'independent-refresh', 'access_token' => 'independent-access']);
        $calls = 0;
        Http::fake(['https://openapi.ctrader.com/apps/token*' => function () use ($demo, &$calls) {
            if (++$calls > 1) {
                $demo->update(['refresh_token' => 'concurrent-reauthorization', 'access_token' => 'reauthorized-access']);
            }

            return Http::response(['accessToken' => 'new-token', 'refreshToken' => 'new-refresh', 'expiresIn' => 3600]);
        }]);
        app(CTraderOAuth::class)->accessToken($demo);
        $this->assertSame('independent-access', $live->fresh()->access_token);
        $demo->refresh()->update(['expires_at' => now()->subMinute()]);
        try {
            app(CTraderOAuth::class)->accessToken($demo);
            $this->fail('A rotated token fingerprint must reject the old response.');
        } catch (ValidationException) {
            $this->assertSame('reauthorized-access', $demo->fresh()->access_token);
        }
        $this->assertSame('independent-refresh', $live->fresh()->refresh_token);
    }

    public function test_user_reimport_invalidates_an_inflight_response_before_any_commit(): void
    {
        [$account,$connection,$client] = $this->fixture();
        $worker = app(WorkerFinancialHistory::class);
        for ($turn = 0; $turn < 5; $turn++) {
            $worker->tick($connection, $client, 'fake-access-token', 'owner');
        }
        $old = DB::table('ctrader_financial_cursors')->where('trading_account_id', $account->id)->first();
        $this->actingAs(User::findOrFail($account->user_id))->postJson('/api/v1/ctrader/financial-sync', ['account_id' => $account->id])->assertAccepted();
        $new = DB::table('ctrader_financial_cursors')->where('trading_account_id', $account->id)->first();
        $this->assertNotSame($old->id, $new->id);
        $worker->tick($connection, $client, 'fake-access-token', 'owner');
        $this->assertDatabaseCount('financial_deals', 0);
        $this->assertDatabaseCount('financial_sync_windows', 0);
        $this->assertDatabaseHas('ctrader_financial_cursors', ['id' => $new->id, 'stage' => 'trader']);
    }

    private function fixture(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10T12:00:00Z'));
        Http::preventStrayRequests();
        config(['financial.history_days' => 1]);
        $connection = CTraderConnection::factory()->create();
        $account = TradingAccount::create(['user_id' => $connection->user_id, 'name' => 'Demo', 'broker' => 'Fake', 'login' => '100', 'platform' => 'ctrader',
            'mode' => 'ctrader_demo', 'currency' => 'USD', 'broker_account_id' => '100', 'ctrader_connection_id' => $connection->id]);
        app(ConnectionLease::class)->acquire($connection->id, 'owner');

        return [$account, $connection->fresh(), new AutonomousHistoryClient];
    }
}

class AutonomousHistoryClient implements AsyncDemoClientContract
{
    public array $requests = [];

    public string $currency = 'USD';

    public bool $hasMore = false;

    private ?array $ready = null;

    private int $baselineTransactions;

    public function __construct()
    {
        $this->baselineTransactions = DB::transactionLevel();
    }

    public function beginRead(int $type, array $payload, int $expectedType): ?string
    {
        if (DB::transactionLevel() !== $this->baselineTransactions) {
            throw new RuntimeException('Network send under an owner lock.');
        }
        $this->requests[] = ['type' => $type, 'payload' => $payload];
        $time = CarbonImmutable::parse('2026-12-09T12:00:00Z')->getTimestampMs();
        $response = match ($type) {
            2121 => ['trader' => ['ctidTraderAccountId' => 100, 'depositAssetId' => 2]],
            2112 => ['asset' => [['assetId' => 2, 'name' => $this->currency]]],
            2133 => ['hasMore' => $this->hasMore, 'deal' => [['dealId' => 1, 'orderId' => 2, 'positionId' => 3, 'symbolId' => 1, 'volume' => 100, 'filledVolume' => 100,
                'createTimestamp' => $time, 'executionTimestamp' => $time, 'tradeSide' => 1, 'dealStatus' => 2, 'commission' => -100, 'moneyDigits' => 2,
                'closePositionDetail' => ['grossProfit' => 1234, 'swap' => 0, 'pnlConversionFee' => 0, 'moneyDigits' => 2]]]],
            2143 => ['depositWithdraw' => [['operationType' => 0, 'balanceHistoryId' => 1, 'changeBalanceTimestamp' => $time, 'delta' => 10000, 'moneyDigits' => 2]]],
        };
        $id = 'read-'.count($this->requests);
        $this->ready = ['id' => $id, 'response' => ['ctidTraderAccountId' => 100, ...$response], 'error' => null];

        return $id;
    }

    public function takeRead(): ?array
    {
        $result = $this->ready;
        $this->ready = null;

        return $result;
    }

    public function connect(): void {}

    public function close(): void {}

    public function drain(): void {}

    public function waitForEvents(float $timeoutSeconds): array
    {
        return [];
    }

    public function request(int $type, array $payload, int $expectedType, ?string $messageId = null): array
    {
        throw new RuntimeException('Blocking reads are forbidden.');
    }
}
