<?php

namespace Tests\Feature;

use App\Models\CTraderConnection;
use App\Models\CTraderSymbol;
use App\Models\TradingAccount;
use App\Services\FinancialLedger;
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\DemoClientFactory;
use App\Trading\CTrader\FinancialHistorySynchronizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use LogicException;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class CTraderFinancialHistorySyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        Sleep::fake();
        config(['ctrader.client_id' => 'fake-app', 'ctrader.client_secret' => 'fake-secret', 'ctrader.redirect_uri' => 'https://example.test/callback']);
    }

    public function test_broker_fills_and_capital_flows_are_imported_once_with_exact_components(): void
    {
        [$account,$connection] = $this->account();
        $client = $this->client();
        $result = $this->sync($account);
        $this->assertTrue($result['complete']);
        $this->assertSame(2, $result['inserted']);
        $this->assertSame(2, $result['requests']);
        $this->assertDatabaseHas('financial_deals', ['trading_account_id' => $account->id, 'external_id' => 'deal:9007199254740993',
            'commission' => '-1.25000000', 'gross_profit' => '12.34000000', 'swap' => '-0.50000000', 'fee' => '-0.10000000', 'cashflow' => '0.00000000',
            'symbol' => 'EURUSD', 'volume' => '1000.00000000', 'basis' => 'deal_cashflow']);
        $this->assertDatabaseHas('financial_deals', ['external_id' => 'cashflow:1', 'cashflow' => '100.00000000', 'gross_profit' => '0.00000000']);
        $this->assertDatabaseHas('financial_sync_windows', ['trading_account_id' => $account->id, 'complete' => true, 'reason' => 'complete']);
        $this->assertNull($connection->fresh()->lease_owner);
        $client->shouldHaveReceived('request')->times(5);
        $this->client();
        $result = $this->sync($account);
        $this->assertSame(0, $result['inserted']);
        $this->assertSame(2, $result['replayed']);
        $this->assertDatabaseCount('financial_deals', 2);
        Http::assertNothingSent();
    }

    public function test_a_busy_copy_lease_or_financial_lock_never_starts_another_client(): void
    {
        [$account,$connection] = $this->account();
        $factory = Mockery::mock(DemoClientFactory::class);
        $factory->shouldNotReceive('make');
        $this->app->instance(DemoClientFactory::class, $factory);
        $connection->update(['lease_owner' => 'existing-copy-worker', 'lease_expires_at' => now()->addMinute()]);
        try {
            $this->sync($account);
            $this->fail('A live copier lease must win.');
        } catch (RuntimeException $exception) {
            $this->assertSame('financial_history_busy', $exception->getMessage());
        }
        $this->assertSame('existing-copy-worker', $connection->fresh()->lease_owner);
        $connection->update(['lease_owner' => null, 'lease_expires_at' => null]);
        $lock = Cache::lock('financial:ctrader:'.$connection->id, 60);
        $this->assertTrue($lock->get());
        try {
            $this->sync($account);
            $this->fail('Concurrent financial imports must not overlap.');
        } catch (RuntimeException $exception) {
            $this->assertSame('financial_history_busy', $exception->getMessage());
        } finally {
            $lock->release();
        }
        $this->assertDatabaseCount('financial_deals', 0);
    }

    public function test_currency_or_account_mismatch_cannot_certify_or_import_any_rows(): void
    {
        [$account] = $this->account();
        $this->client([2112 => ['ctidTraderAccountId' => 100, 'asset' => [['assetId' => 2, 'name' => 'BITCOIN']]]]);
        try {
            $this->sync($account);
            $this->fail('The account currency must be proved by broker data.');
        } catch (RuntimeException $exception) {
            $this->assertSame('financial_history_currency_unavailable', $exception->getMessage());
        }
        $this->client([2133 => ['ctidTraderAccountId' => 101, 'deal' => [$this->deal()], 'hasMore' => false]]);
        try {
            $this->sync($account);
            $this->fail('Another account response must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('financial_history_account_mismatch', $exception->getMessage());
        }
        $this->assertDatabaseCount('financial_deals', 0);
        $this->assertDatabaseCount('financial_sync_windows', 0);
    }

    public function test_token_rotation_during_io_prevents_all_persistence(): void
    {
        [$account,$connection] = $this->account();
        $this->client([2143 => function (array $payload, array $response) use ($connection): array {
            $connection->update(['access_token' => 'rotated-secret-not-for-output']);

            return $response;
        }]);
        try {
            $this->sync($account);
            $this->fail('The old authenticated session cannot write after token rotation.');
        } catch (RuntimeException $exception) {
            $this->assertSame('financial_history_ownership_changed', $exception->getMessage());
        }
        $this->assertDatabaseCount('financial_deals', 0);
        $this->assertDatabaseCount('financial_sync_windows', 0);
        $this->assertNull($connection->fresh()->lease_owner);
    }

    public function test_lost_lease_does_not_write_or_release_the_new_owners_lease(): void
    {
        [$account,$connection] = $this->account();
        $this->client([2143 => function (array $payload, array $response) use ($connection): array {
            $connection->update(['lease_owner' => 'replacement-owner', 'lease_expires_at' => now()->addMinute()]);

            return $response;
        }]);
        try {
            $this->sync($account);
            $this->fail('A replaced lease cannot write broker history.');
        } catch (RuntimeException $exception) {
            $this->assertSame('ctrader_worker_lease_lost', $exception->getMessage());
        }
        $this->assertDatabaseCount('financial_deals', 0);
        $this->assertDatabaseCount('financial_sync_windows', 0);
        $this->assertSame('replacement-owner', $connection->fresh()->lease_owner);
    }

    public function test_revocation_or_account_reassignment_during_io_prevents_persistence(): void
    {
        [$account,$connection] = $this->account();
        $this->client([2143 => function (array $payload, array $response) use ($connection): array {
            $connection->update(['status' => 'revoked', 'access_token' => null, 'refresh_token' => null]);

            return $response;
        }]);
        try {
            $this->sync($account);
            $this->fail('Revoked authorization must not write broker history.');
        } catch (RuntimeException $exception) {
            $this->assertSame('ctrader_worker_lease_lost', $exception->getMessage());
        }
        $this->assertDatabaseCount('financial_deals', 0);
        $this->assertDatabaseCount('financial_sync_windows', 0);
        $this->assertNull($connection->fresh()->lease_owner);
    }

    public function test_captured_account_identity_is_rechecked_after_network_io(): void
    {
        [$account] = $this->account();
        $this->client([2143 => function (array $payload, array $response) use ($account): array {
            TradingAccount::whereKey($account->id)->update(['currency' => 'EUR']);

            return $response;
        }]);
        try {
            $this->sync($account);
            $this->fail('A changed account cannot receive history in its former currency.');
        } catch (RuntimeException $exception) {
            $this->assertSame('financial_history_ownership_changed', $exception->getMessage());
        }
        $this->assertDatabaseCount('financial_deals', 0);
        $this->assertDatabaseCount('financial_sync_windows', 0);
    }

    public function test_ledger_batches_are_bounded_and_all_pages_are_committed_in_one_import(): void
    {
        [$account] = $this->account();
        $cashflows = [];
        for ($id = 1; $id <= 201; $id++) {
            $cashflows[] = ['operationType' => 0, 'balanceHistoryId' => $id, 'delta' => 100, 'moneyDigits' => 2, 'changeBalanceTimestamp' => 1796119200123];
        }
        $this->client([2143 => ['ctidTraderAccountId' => 100, 'depositWithdraw' => $cashflows]]);
        $result = $this->sync($account);
        $this->assertSame(202, $result['inserted']);
        $this->assertTrue($result['complete']);
        $this->assertDatabaseCount('financial_deals', 202);
        $this->assertDatabaseCount('financial_sync_windows', 1);
    }

    public function test_missing_cost_components_are_visible_but_never_certified_complete(): void
    {
        [$account] = $this->account();
        $this->client([2133 => ['ctidTraderAccountId' => 100, 'deal' => [$this->deal(['closePositionDetail' => ['grossProfit' => 1234, 'swap' => 0, 'moneyDigits' => 2]])], 'hasMore' => false]]);
        $result = $this->sync($account);
        $this->assertFalse($result['complete']);
        $this->assertSame('missing_cost_components', $result['reason']);
        $this->assertDatabaseHas('financial_deals', ['external_id' => 'deal:9007199254740993', 'costs_complete' => false, 'fee' => '0.00000000']);
        $this->assertDatabaseHas('financial_sync_windows', ['complete' => false, 'reason' => 'missing_cost_components']);
    }

    public function test_newer_broker_revision_updates_a_fill_but_unversioned_drift_marks_coverage_incomplete(): void
    {
        [$account] = $this->account();
        $this->client();
        $this->sync($account);
        $this->client([2133 => ['ctidTraderAccountId' => 100, 'deal' => [$this->deal(['commission' => -150, 'utcLastUpdateTimestamp' => 1796119200125])], 'hasMore' => false]]);
        $result = $this->sync($account);
        $this->assertSame(1, $result['revised']);
        $this->assertTrue($result['complete']);
        $this->assertDatabaseCount('financial_deal_revisions', 1);
        $this->assertDatabaseHas('financial_deals', ['external_id' => 'deal:9007199254740993', 'commission' => '-1.50000000']);
        $this->client([2133 => ['ctidTraderAccountId' => 100, 'deal' => [$this->deal(['commission' => -160, 'utcLastUpdateTimestamp' => 1796119200125])], 'hasMore' => false]]);
        $result = $this->sync($account);
        $this->assertSame(1, $result['conflicts']);
        $this->assertFalse($result['complete']);
        $this->assertDatabaseHas('financial_sync_windows', ['complete' => false, 'reason' => 'financial_history_conflict']);
    }

    public function test_failure_during_ledger_commit_rolls_back_rows_and_coverage_together(): void
    {
        [$account] = $this->account();
        $this->client();
        $ledger = Mockery::mock(FinancialLedger::class)->makePartial();
        $ledger->shouldReceive('coverage')->once()->andThrow(new RuntimeException('persistence_failed'));
        $this->app->instance(FinancialLedger::class, $ledger);
        try {
            $this->sync($account);
            $this->fail('An incomplete commit must roll back.');
        } catch (RuntimeException $exception) {
            $this->assertSame('persistence_failed', $exception->getMessage());
        }
        $this->assertDatabaseCount('financial_deals', 0);
        $this->assertDatabaseCount('financial_sync_windows', 0);
    }

    public function test_cli_is_bounded_and_never_echoes_a_broker_exception_or_secret(): void
    {
        [$account] = $this->account();
        $sync = Mockery::mock(FinancialHistorySynchronizer::class);
        $sync->shouldNotReceive('sync');
        $this->app->instance(FinancialHistorySynchronizer::class, $sync);
        $this->artisan('ctrader:financial-sync', ['account' => $account->id, '--max-requests' => '21'])->expectsOutputToContain('financial_history_bounds_invalid')->assertFailed();
        $sync->shouldReceive('sync')->once()->andThrow(new RuntimeException('broker-secret-token-should-never-be-logged'));
        $this->artisan('ctrader:financial-sync', ['account' => $account->id])->expectsOutputToContain('financial_history_sync_failed')->assertFailed();
    }

    private function account(): array
    {
        $connection = CTraderConnection::factory()->create();
        $account = TradingAccount::create(['user_id' => $connection->user_id, 'ctrader_connection_id' => $connection->id, 'broker_account_id' => '100',
            'name' => 'Verified demo', 'broker' => 'Fake broker', 'login' => '12345', 'platform' => 'ctrader', 'mode' => 'ctrader_demo', 'currency' => 'USD', 'account_type' => 'HEDGED']);
        CTraderSymbol::create(['trading_account_id' => $account->id, 'broker_symbol_id' => '1', 'name' => 'EURUSD', 'enabled' => true,
            'lot_size' => 10000000, 'min_volume' => 100000, 'max_volume' => 1000000000, 'step_volume' => 100000, 'details_at' => now()]);

        return [$account, $connection];
    }

    private function sync(TradingAccount $account): array
    {
        return app(FinancialHistorySynchronizer::class)->sync($account, 1796119200000, 1796119201000);
    }

    private function deal(array $overrides = []): array
    {
        return [...['dealId' => '9007199254740993', 'orderId' => 20, 'positionId' => 30, 'symbolId' => 1, 'volume' => 100000, 'filledVolume' => 100000,
            'createTimestamp' => 1796119200120, 'executionTimestamp' => 1796119200123, 'utcLastUpdateTimestamp' => 1796119200124, 'tradeSide' => 1,
            'dealStatus' => 2, 'commission' => -125, 'moneyDigits' => 2, 'executionPrice' => 1.2345,
            'closePositionDetail' => ['grossProfit' => 1234, 'swap' => -50, 'commission' => -999, 'pnlConversionFee' => 10, 'moneyDigits' => 2]], ...$overrides];
    }

    private function client(array $overrides = []): MockInterface
    {
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('connect')->once();
        $client->shouldReceive('close')->once();
        $client->shouldReceive('request')->andReturnUsing(function (int $type, array $payload) use ($overrides): array {
            $response = match ($type) {
                2102 => ['ctidTraderAccountId' => 100],
                2121 => ['ctidTraderAccountId' => 100, 'trader' => ['ctidTraderAccountId' => 100, 'depositAssetId' => 2]],
                2112 => ['ctidTraderAccountId' => 100, 'asset' => [['assetId' => 2, 'name' => 'USD']]],
                2133 => ['ctidTraderAccountId' => 100, 'deal' => [$this->deal()], 'hasMore' => false],
                2143 => ['ctidTraderAccountId' => 100, 'depositWithdraw' => [['operationType' => 0, 'balanceHistoryId' => 1, 'delta' => 10000, 'moneyDigits' => 2, 'changeBalanceTimestamp' => 1796119200123]]],
                default => throw new LogicException('Unexpected request type'),
            };

            return isset($overrides[$type]) ? (is_callable($overrides[$type]) ? $overrides[$type]($payload, $response) : $overrides[$type]) : $response;
        });
        $factory = Mockery::mock(DemoClientFactory::class);
        $factory->shouldReceive('make')->once()->andReturn($client);
        $this->app->instance(DemoClientFactory::class,$factory);

        return $client;
    }
}
