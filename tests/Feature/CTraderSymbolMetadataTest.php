<?php

namespace Tests\Feature;

use App\Models\CTraderConnection;
use App\Models\CTraderSymbol;
use App\Models\TradingAccount;
use App\Models\User;
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\DemoClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use LogicException;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CTraderSymbolMetadataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ctrader.client_id' => 'fake-app', 'ctrader.client_secret' => 'fake-client-secret', 'ctrader.redirect_uri' => 'https://duplikat.test/api/v1/ctrader/callback']);
    }

    public function test_sync_imports_currencies_from_assets_and_digits_without_additional_requests(): void
    {
        $this->authenticateConnection();
        $client = $this->discoveryClient();

        $this->postJson('/api/v1/ctrader/sync')->assertOk()->assertJsonPath('imported', 1);

        $this->assertDatabaseHas('ctrader_symbols', ['broker_symbol_id' => '1', 'name' => 'EURUSD.a', 'digits' => 5, 'base_currency' => 'EUR', 'quote_currency' => 'USD']);
        $client->shouldHaveReceived('request')->times(6);
        $client->shouldHaveReceived('request')->with(2112, ['ctidTraderAccountId' => 100], 2113)->once();
        $client->shouldHaveReceived('request')->with(2116, ['ctidTraderAccountId' => 100, 'symbolId' => [1]], 2117)->once();
        Http::assertNothingSent();
    }

    public function test_sync_clears_obsolete_metadata_when_the_broker_omits_it(): void
    {
        $this->authenticateConnection();
        $this->discoveryClient();
        $this->postJson('/api/v1/ctrader/sync')->assertOk();
        $symbol = CTraderSymbol::firstOrFail();
        $this->assertSame(5, $symbol->digits);

        $this->discoveryClient([
            2114 => ['ctidTraderAccountId' => 100, 'symbol' => [['symbolId' => 1, 'symbolName' => 'EURUSD.a', 'enabled' => true]]],
            2116 => ['ctidTraderAccountId' => 100, 'symbol' => [$this->symbolDetails(1, ['digits' => null])]],
        ]);
        $this->postJson('/api/v1/ctrader/sync')->assertOk();

        $this->assertDatabaseCount('ctrader_symbols', 1);
        $this->assertDatabaseHas('ctrader_symbols', ['id' => $symbol->id, 'digits' => null, 'base_currency' => null, 'quote_currency' => null, 'enabled' => true]);
    }

    public function test_sync_skips_a_non_currency_deposit_asset_before_persisting_an_account(): void
    {
        $connection = $this->authenticateConnection();
        $client = $this->discoveryClient([
            2112 => ['ctidTraderAccountId' => 100, 'asset' => [['assetId' => 1, 'name' => 'EUR'], ['assetId' => 2, 'name' => 'BITCOIN']]],
        ]);

        $this->postJson('/api/v1/ctrader/sync')->assertOk()->assertJsonPath('imported', 0)
            ->assertJsonPath('skipped.0.account_id', '100')->assertJsonPath('skipped.0.reason', 'deposit_currency_unavailable');

        $this->assertDatabaseCount('trading_accounts', 0);
        $this->assertDatabaseCount('ctrader_symbols', 0);
        $this->assertNull($connection->fresh()->lease_owner);
        $client->shouldHaveReceived('request')->times(4);
        Http::assertNothingSent();
    }

    #[DataProvider('digitsValues')]
    public function test_sync_retains_only_supported_digits(mixed $digits, ?int $expected): void
    {
        $this->authenticateConnection();
        $this->discoveryClient([2116 => ['ctidTraderAccountId' => 100, 'symbol' => [$this->symbolDetails(1, ['digits' => $digits])]]]);

        $this->postJson('/api/v1/ctrader/sync')->assertOk();

        $this->assertSame($expected, CTraderSymbol::firstOrFail()->digits);
    }

    public static function digitsValues(): array
    {
        return [
            'zero' => [0, 0],
            'upper bound' => [10, 10],
            'negative' => [-1, null],
            'above bound' => [11, null],
            'fraction' => [5.5, null],
            'boolean' => [true, null],
            'missing' => [null, null],
            'nonnumeric' => ['unknown', null],
        ];
    }

    #[DataProvider('untrustedAssets')]
    public function test_sync_does_not_infer_currencies_from_symbol_names(array $assets, mixed $baseAssetId): void
    {
        $this->authenticateConnection();
        $this->discoveryClient([
            2112 => ['ctidTraderAccountId' => 100, 'asset' => [['assetId' => 2, 'name' => 'USD'], ...$assets]],
            2114 => ['ctidTraderAccountId' => 100, 'symbol' => [$this->lightSymbol(1, 'EURUSD', ['baseAssetId' => $baseAssetId])]],
        ]);

        $this->postJson('/api/v1/ctrader/sync')->assertOk()->assertJsonPath('imported', 1);

        $this->assertDatabaseHas('ctrader_symbols', ['name' => 'EURUSD', 'base_currency' => null, 'quote_currency' => 'USD']);
    }

    public static function untrustedAssets(): array
    {
        return [
            'unknown asset ID' => [[], 1],
            'duplicate identical asset ID' => [[['assetId' => 1, 'name' => 'EUR'], ['assetId' => 1, 'name' => 'EUR']], 1],
            'duplicate conflicting asset ID' => [[['assetId' => 1, 'name' => 'EUR'], ['assetId' => 1, 'name' => 'GBP']], 1],
            'lowercase asset name' => [[['assetId' => 1, 'name' => 'eur']], 1],
            'malformed asset identifier' => [[['assetId' => 1, 'name' => 'GOLD/USD']], 1],
            'malformed asset reference' => [[['assetId' => 1, 'name' => 'EUR']], []],
        ];
    }

    #[DataProvider('accountScopedMessages')]
    public function test_sync_returns_422_when_a_response_belongs_to_another_account(int $type): void
    {
        $connection = $this->authenticateConnection();
        $this->discoveryClient([$type => fn (array $payload, array $response): array => [...$response, 'ctidTraderAccountId' => 200]]);

        $this->postJson('/api/v1/ctrader/sync')->assertUnprocessable()->assertJsonValidationErrors('ctrader');

        $this->assertDatabaseCount('trading_accounts', 0);
        $this->assertDatabaseCount('ctrader_symbols', 0);
        $this->assertNull($connection->fresh()->lease_owner);
    }

    public static function accountScopedMessages(): array
    {
        return ['authorization' => [2102], 'trader' => [2121], 'assets' => [2112], 'symbol list' => [2114], 'symbol details' => [2116]];
    }

    public function test_sync_returns_422_when_nested_trader_identity_belongs_to_another_account(): void
    {
        $this->authenticateConnection();
        $this->discoveryClient([2121 => fn (array $payload, array $response): array => [...$response, 'trader' => [...$response['trader'], 'ctidTraderAccountId' => 200]]]);

        $this->postJson('/api/v1/ctrader/sync')->assertUnprocessable()->assertJsonValidationErrors('ctrader');

        $this->assertDatabaseCount('trading_accounts', 0);
    }

    public function test_sync_uses_each_accounts_own_asset_catalog(): void
    {
        $this->authenticateConnection();
        $this->discoveryClient([
            2149 => ['permissionScope' => 'SCOPE_TRADE', 'ctidTraderAccount' => [['ctidTraderAccountId' => 100, 'isLive' => false], ['ctidTraderAccountId' => 200, 'isLive' => false]]],
            2112 => fn (array $payload): array => ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'asset' => [['assetId' => 1, 'name' => $payload['ctidTraderAccountId'] === 100 ? 'EUR' : 'GBP'], ['assetId' => 2, 'name' => 'USD']]],
        ]);

        $this->postJson('/api/v1/ctrader/sync')->assertOk()->assertJsonPath('imported', 2);

        $accounts = TradingAccount::all()->keyBy('broker_account_id');
        $this->assertDatabaseHas('ctrader_symbols', ['trading_account_id' => $accounts['100']->id, 'broker_symbol_id' => '1', 'base_currency' => 'EUR']);
        $this->assertDatabaseHas('ctrader_symbols', ['trading_account_id' => $accounts['200']->id, 'broker_symbol_id' => '1', 'base_currency' => 'GBP']);
    }

    public function test_sync_chunks_details_and_ignores_symbols_outside_the_requested_batch(): void
    {
        $this->authenticateConnection();
        $symbols = array_map(fn (int $id): array => $this->lightSymbol($id, 'PAIR'.$id), range(1, 51));
        $client = $this->discoveryClient([
            2114 => ['ctidTraderAccountId' => 100, 'symbol' => $symbols],
            2116 => function (array $payload): array {
                $details = array_map(fn (int $id): array => $this->symbolDetails($id), $payload['symbolId']);
                if ($payload['symbolId'][0] === 1) {
                    $details[] = $this->symbolDetails(51, ['digits' => 9]);
                }

                return ['ctidTraderAccountId' => 100, 'symbol' => $details];
            },
        ]);

        $this->postJson('/api/v1/ctrader/sync')->assertOk()->assertJsonPath('imported', 1);

        $this->assertDatabaseCount('ctrader_symbols', 51);
        $this->assertDatabaseHas('ctrader_symbols', ['broker_symbol_id' => '51', 'name' => 'PAIR51', 'digits' => 5]);
        $client->shouldHaveReceived('request')->with(2116, ['ctidTraderAccountId' => 100, 'symbolId' => range(1, 50)], 2117)->once();
        $client->shouldHaveReceived('request')->with(2116, ['ctidTraderAccountId' => 100, 'symbolId' => [51]], 2117)->once();
        $client->shouldHaveReceived('request')->times(7);
    }

    public function test_sync_skips_ambiguous_symbol_details(): void
    {
        $this->authenticateConnection();
        $this->discoveryClient([2116 => ['ctidTraderAccountId' => 100, 'symbol' => [$this->symbolDetails(1), $this->symbolDetails(1, ['digits' => 4])]]]);

        $this->postJson('/api/v1/ctrader/sync')->assertOk()->assertJsonPath('imported', 1);

        $this->assertDatabaseCount('ctrader_symbols', 0);
    }

    public function test_sync_does_not_request_details_for_duplicate_symbol_ids_in_the_catalog(): void
    {
        $this->authenticateConnection();
        $client = $this->discoveryClient([2114 => ['ctidTraderAccountId' => 100, 'symbol' => [$this->lightSymbol(1, 'EURUSD.a'), $this->lightSymbol(1, 'GBPUSD.a')]]]);

        $this->postJson('/api/v1/ctrader/sync')->assertOk()->assertJsonPath('imported', 1);

        $this->assertDatabaseCount('ctrader_symbols', 0);
        $client->shouldNotHaveReceived('request', [2116, ['ctidTraderAccountId' => 100, 'symbolId' => [1]], 2117]);
    }

    public function test_sync_returns_422_when_two_broker_ids_have_the_same_name(): void
    {
        $this->authenticateConnection();
        $this->discoveryClient([
            2114 => ['ctidTraderAccountId' => 100, 'symbol' => [$this->lightSymbol(1, 'EURUSD.a'), $this->lightSymbol(2, 'EURUSD.a')]],
            2116 => ['ctidTraderAccountId' => 100, 'symbol' => [$this->symbolDetails(1), $this->symbolDetails(2)]],
        ]);

        $this->postJson('/api/v1/ctrader/sync')->assertUnprocessable()->assertJsonValidationErrors('ctrader');

        $this->assertDatabaseCount('trading_accounts', 0);
        $this->assertDatabaseCount('ctrader_symbols', 0);
    }

    public function test_sync_allows_a_broker_to_rename_the_same_symbol_identity(): void
    {
        $this->authenticateConnection();
        $this->discoveryClient();
        $this->postJson('/api/v1/ctrader/sync')->assertOk();
        $symbol = CTraderSymbol::firstOrFail();
        $this->discoveryClient([2114 => ['ctidTraderAccountId' => 100, 'symbol' => [$this->lightSymbol(1, 'EURUSD.new')]]]);

        $this->postJson('/api/v1/ctrader/sync')->assertOk();

        $this->assertDatabaseCount('ctrader_symbols', 1);
        $this->assertDatabaseHas('ctrader_symbols', ['id' => $symbol->id, 'broker_symbol_id' => '1', 'name' => 'EURUSD.new']);
    }

    public function test_sync_returns_422_without_reassigning_an_existing_name_to_another_symbol_identity(): void
    {
        $this->authenticateConnection();
        $this->discoveryClient();
        $this->postJson('/api/v1/ctrader/sync')->assertOk();
        $symbol = CTraderSymbol::firstOrFail();
        $this->discoveryClient([
            2114 => ['ctidTraderAccountId' => 100, 'symbol' => [$this->lightSymbol(2, 'EURUSD.a')]],
            2116 => ['ctidTraderAccountId' => 100, 'symbol' => [$this->symbolDetails(2, ['digits' => 4])]],
        ]);

        $this->postJson('/api/v1/ctrader/sync')->assertUnprocessable()->assertJsonValidationErrors('ctrader');

        $this->assertDatabaseCount('ctrader_symbols', 1);
        $this->assertDatabaseHas('ctrader_symbols', ['id' => $symbol->id, 'broker_symbol_id' => '1', 'name' => 'EURUSD.a', 'digits' => 5, 'enabled' => true]);
    }

    private function authenticateConnection(): CTraderConnection
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        $connection = CTraderConnection::factory()->create();
        $this->actingAs(User::findOrFail($connection->user_id));

        return $connection;
    }

    private function lightSymbol(int $id, string $name, array $overrides = []): array
    {
        return [...['symbolId' => $id, 'symbolName' => $name, 'enabled' => true, 'baseAssetId' => 1, 'quoteAssetId' => 2], ...$overrides];
    }

    private function symbolDetails(int $id, array $overrides = []): array
    {
        return [...['symbolId' => $id, 'tradingMode' => 'ENABLED', 'digits' => 5, 'lotSize' => 10000000, 'minVolume' => 100000, 'maxVolume' => 1000000000, 'stepVolume' => 100000], ...$overrides];
    }

    private function discoveryClient(array $overrides = []): MockInterface
    {
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('connect')->once();
        $client->shouldReceive('close')->once();
        $client->shouldReceive('request')->andReturnUsing(function (int $type, array $payload) use ($overrides): array {
            $response = match ($type) {
                2149 => ['permissionScope' => 'SCOPE_TRADE', 'ctidTraderAccount' => [['ctidTraderAccountId' => 100, 'isLive' => false]]],
                2102 => ['ctidTraderAccountId' => $payload['ctidTraderAccountId']],
                2121 => ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'trader' => ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'accessRights' => 'FULL_ACCESS', 'accountType' => 'HEDGED', 'depositAssetId' => 2, 'traderLogin' => 12345]],
                2112 => ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'asset' => [['assetId' => 1, 'name' => 'EUR'], ['assetId' => 2, 'name' => 'USD']]],
                2114 => ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'symbol' => [$this->lightSymbol(1, 'EURUSD.a')]],
                2116 => ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'symbol' => [$this->symbolDetails(1)]],
                default => throw new LogicException('Unexpected cTrader request type'),
            };

            return isset($overrides[$type]) ? (is_callable($overrides[$type]) ? $overrides[$type]($payload, $response) : $overrides[$type]) : $response;
        });
        $factory = Mockery::mock(DemoClientFactory::class);
        $factory->shouldReceive('make')->once()->andReturn($client);
        $this->app->instance(DemoClientFactory::class, $factory);

        return $client;
    }
}
