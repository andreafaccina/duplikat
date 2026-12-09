<?php

namespace Tests\Feature;

use App\Models\CopyRule;
use App\Models\CTraderConnection;
use App\Models\CTraderSymbol;
use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Models\TradingAccount;
use App\Models\User;
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\DemoClientFactory;
use App\Trading\MasterSources;
use App\Trading\Terminal\TerminalCoordinator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class GenericSymbolApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_metals_are_discovered_mapped_sized_and_reconciled_using_broker_specs(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $source = $this->terminal($owner, $this->spec('GOLD.m'));
        $target = $this->terminal($owner, $this->spec('XAUUSD.a'));
        $master = $source->account->fresh();
        $follower = $target->account->fresh();
        $mapping = ['XAUUSD' => ['master' => 'GOLD.m', 'follower' => 'XAUUSD.a']];
        $this->actingAs($owner);

        $catalog = $this->getJson($this->catalogUrl($master, $follower))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $metal = collect($catalog->json('symbols'))->firstWhere('canonical', 'XAUUSD');
        $this->assertSame([['master' => 'GOLD.m', 'follower' => 'XAUUSD.a']], $metal['compatible_pairs']);
        $rule = $this->postJson('/api/v1/rules', $this->rule($master, $follower, 'XAUUSD', $mapping))->assertCreated()->json();
        $this->postJson('/api/v1/rule-volume-preview', $this->preview($master, $follower, 'XAUUSD', $mapping))
            ->assertOk()->assertJsonPath('state', 'calculated')->assertJsonPath('volume.rounded', '0.100000');
        CopyRule::findOrFail($rule['id'])->update(['created_at' => now()->subSeconds(10)]);
        $source->snapshot->update(['positions' => [['position_ref' => 'gold-1', 'ticket' => '7001', 'symbol' => 'GOLD.m', 'side' => 'buy',
            'volume_micros' => 100000, 'opened_at' => now()->subSecond()->getTimestampMs(), 'stop_loss' => '0', 'take_profit' => '0', 'magic' => 0, 'comment' => '']]]);

        app(TerminalCoordinator::class)->reconcile($owner->id);

        $this->assertDatabaseHas('terminal_commands', ['kind' => 'open', 'status' => 'queued']);
        $this->assertDatabaseHas('terminal_copies', ['copy_rule_id' => $rule['id'], 'symbol' => 'GOLD.m', 'target_symbol' => 'XAUUSD.a']);
    }

    public function test_matching_index_names_and_contracts_without_underlying_proof_are_rejected(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $spec = $this->spec('US500', ['base_currency' => 'USD', 'quote_currency' => 'USD', 'contract_size' => '1']);
        $master = $this->terminal($owner, $spec)->account->fresh();
        $follower = $this->terminal($owner, $spec)->account->fresh();
        $this->actingAs($owner);

        $catalog = $this->getJson($this->catalogUrl($master, $follower))->assertOk();
        $this->assertNotContains('US500', array_column($catalog->json('symbols'), 'canonical'));
        $this->postJson('/api/v1/rules', $this->rule($master, $follower, 'US500'))->assertUnprocessable()->assertJsonValidationErrors('symbol_mappings');
        $this->postJson('/api/v1/rule-volume-preview', $this->preview($master, $follower, 'US500'))->assertOk()->assertJsonPath('detail_code', 'mapping_mismatch');
        $this->assertDatabaseCount('copy_rules', 0);
        $this->assertDatabaseCount('terminal_commands', 0);
    }

    public function test_matching_isin_proves_a_security_without_inventing_a_currency_pair(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $security = ['base_currency' => 'USD', 'quote_currency' => 'USD', 'contract_size' => '1', 'isin' => 'US0378331005'];
        $master = $this->terminal($owner, $this->spec('AAPL', $security))->account->fresh();
        $follower = $this->terminal($owner, $this->spec('AAPL.cash', $security))->account->fresh();
        $mapping = ['AAPL' => ['master' => 'AAPL', 'follower' => 'AAPL.cash']];

        $this->actingAs($owner)->postJson('/api/v1/rules', $this->rule($master, $follower, 'AAPL', $mapping))->assertCreated();
        $this->postJson('/api/v1/rule-volume-preview', $this->preview($master, $follower, 'AAPL', $mapping))
            ->assertOk()->assertJsonPath('state', 'calculated')->assertJsonPath('symbol.follower', 'AAPL.cash');
    }

    #[DataProvider('incompatibleSpecifications')]
    public function test_generic_mappings_fail_closed_when_economic_instrument_metadata_differs(array $changes): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $master = $this->terminal($owner, $this->spec('XAUUSD'))->account->fresh();
        $follower = $this->terminal($owner, $this->spec('GOLD', $changes))->account->fresh();
        $mapping = ['XAUUSD' => ['master' => 'XAUUSD', 'follower' => 'GOLD']];

        $this->actingAs($owner)->postJson('/api/v1/rules', $this->rule($master, $follower, 'XAUUSD', $mapping))->assertUnprocessable()->assertJsonValidationErrors('symbol_mappings');
        $this->postJson('/api/v1/rule-volume-preview', $this->preview($master, $follower, 'XAUUSD', $mapping))->assertOk()->assertJsonPath('detail_code', 'mapping_mismatch');
    }

    public static function incompatibleSpecifications(): array
    {
        return ['different underlying' => [['base_currency' => 'XAG']], 'different quote' => [['quote_currency' => 'EUR']],
            'contract multiplier' => [['contract_size' => '10']], 'price precision' => [['digits' => 3]],
            'missing identity' => [['base_currency' => null, 'quote_currency' => null]], 'cash versus future' => [['expiration_at' => 1893456000000]],
            'security identifier on only one side' => [['isin' => 'US0378331005']]];
    }

    public function test_matching_ctrader_symbol_ids_inside_one_oauth_connection_do_not_prove_instrument_identity(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $connection = CTraderConnection::factory()->create(['user_id' => $owner->id]);
        $spec = ['name' => 'US500', 'broker_symbol_id' => '500', 'base_currency' => 'USD', 'quote_currency' => 'USD', 'lot_size' => 100];
        [$master] = $this->ctrader($owner, $spec, $connection);
        [$follower, $target] = $this->ctrader($owner, $spec, $connection);
        $this->actingAs($owner);

        $catalog = $this->getJson($this->catalogUrl($master, $follower))->assertOk();
        $this->assertNotContains('US500', array_column($catalog->json('symbols'), 'canonical'));
        $this->postJson('/api/v1/rule-volume-preview', $this->preview($master, $follower, 'US500'))->assertOk()
            ->assertJsonPath('state', 'unavailable')->assertJsonPath('detail_code', 'mapping_mismatch');
        $target->update(['broker_symbol_id' => '501']);
        $this->postJson('/api/v1/rules', $this->rule($master, $follower, 'US500'))->assertUnprocessable();
        $this->postJson('/api/v1/rule-volume-preview', $this->preview($master, $follower, 'US500'))->assertOk()->assertJsonPath('detail_code', 'mapping_mismatch');
        $target->update(['broker_symbol_id' => '500']);
        $this->postJson('/api/v1/rules', $this->rule($master, $follower, 'US500'))->assertUnprocessable()->assertJsonValidationErrors('symbol_mappings');
        $this->assertDatabaseCount('copy_rules', 0);
    }

    #[DataProvider('crossDirections')]
    public function test_cross_platform_catalog_rule_and_volume_preview_use_the_same_verified_instrument(bool $ctraderMaster): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $terminal = $this->terminal($owner, $this->spec('GOLD.mt'))->account->fresh();
        [$ctrader] = $this->ctrader($owner, ['name' => 'XAUUSD', 'base_currency' => 'XAU', 'quote_currency' => 'USD', 'lot_size' => 10000]);
        [$master, $follower] = $ctraderMaster ? [$ctrader, $terminal] : [$terminal, $ctrader];
        $mapping = ['XAUUSD' => ['master' => $ctraderMaster ? 'XAUUSD' : 'GOLD.mt', 'follower' => $ctraderMaster ? 'GOLD.mt' : 'XAUUSD']];
        $this->actingAs($owner);

        $catalog = $this->getJson($this->catalogUrl($master, $follower))->assertOk()->assertJsonPath('supported', true);
        $metal = collect($catalog->json('symbols'))->firstWhere('canonical', 'XAUUSD');
        $this->assertSame([$mapping['XAUUSD']], $metal['compatible_pairs']);
        $this->postJson('/api/v1/rules', $this->rule($master, $follower, 'XAUUSD', $mapping))->assertCreated();
        $this->postJson('/api/v1/rule-volume-preview', $this->preview($master, $follower, 'XAUUSD', $mapping))->assertOk()
            ->assertJsonPath('state', 'calculated')->assertJsonPath('volume.rounded', '0.100000')
            ->assertJsonPath('volume.native.unit', $ctraderMaster ? 'micro_lots' : 'ctrader_cents');
    }

    public static function crossDirections(): array
    {
        return [[true], [false]];
    }

    public function test_cross_preview_reads_only_local_specifications_and_never_touches_execution_or_private_tokens(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $master = $this->terminal($owner, $this->spec('XAUUSD'))->account->fresh();
        [$follower] = $this->ctrader($owner, ['name' => 'XAUUSD', 'base_currency' => 'XAU', 'quote_currency' => 'USD', 'lot_size' => 10000]);
        DB::table('ctrader_connections')->update(['access_token' => 'INVALID_PRIVATE_CIPHERTEXT', 'refresh_token' => 'PRIVATE_REFRESH']);
        Http::preventStrayRequests();
        Queue::fake();
        $this->mock(DemoClientFactory::class)->shouldNotReceive('make');
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->actingAs($owner)->postJson('/api/v1/rule-volume-preview', $this->preview($master, $follower, 'XAUUSD'))
            ->assertOk()->assertJsonPath('state', 'calculated')->assertDontSee('PRIVATE_');

        foreach ($queries as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|create|drop|alter)\b/i', $query);
        }
        $sql = strtolower(implode("\n", $queries));
        foreach (['positions', 'account_state', 'access_token', 'refresh_token', 'token_hash', 'session_id', 'billing_', 'audit_entries', 'commands'] as $private) {
            $this->assertStringNotContainsString($private, $sql);
        }
        $this->assertDatabaseCount('copy_rules', 0);
        $this->assertDatabaseCount('audit_entries', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_ten_generic_symbols_are_portable_in_templates_and_paper_rules_and_eleven_are_rejected(): void
    {
        $owner = User::factory()->create();
        $symbols = ['AUDUSD', 'USDJPY', 'USDCAD', 'USDCHF', 'NZDUSD', 'XAUUSD', 'XAGUSD', 'BTCUSD', 'ETHUSD', 'US500'];
        $master = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Master', 'platform' => 'paper', 'broker' => 'Paper', 'login' => '1']);
        $follower = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Follower', 'platform' => 'paper', 'broker' => 'Paper', 'login' => '2']);
        $this->actingAs($owner);

        $this->postJson('/api/v1/rules', [...$this->rule($master, $follower, 'XAUUSD'), 'symbols' => [...$symbols, 'SOLUSD']])->assertUnprocessable()->assertJsonValidationErrors('symbols');
        $this->postJson('/api/v1/rules', [...$this->rule($master, $follower, 'XAUUSD'), 'symbols' => $symbols])->assertCreated()->assertJsonCount(10, 'symbols');
        $template = ['name' => 'Multi asset', 'multiplier_bps' => 10000, 'fixed_volume_micros' => null, 'symbols' => $symbols, 'opening_policy' => null];
        $this->postJson('/api/v1/rule-templates', $template)->assertCreated()->assertJsonCount(10, 'template.symbols');
        $this->postJson('/api/v1/rule-templates', [...$template, 'name' => 'Equity', 'risk_policy' => ['mode' => 'equity_proportional']])
            ->assertCreated()->assertJsonPath('template.risk_policy.mode', 'equity_proportional');
        $this->postJson('/api/v1/rule-templates', [...$template, 'name' => 'Invalid risk', 'fixed_volume_micros' => 10000, 'risk_policy' => ['mode' => 'equity_proportional']])
            ->assertUnprocessable()->assertJsonValidationErrors('risk_policy');
        $this->postJson('/api/v1/rule-volume-preview', $this->preview($master, $follower, 'ETHUSD'))->assertOk()->assertJsonPath('state', 'calculated');
    }

    public function test_asset_code_migration_refuses_lossy_rollback(): void
    {
        CTraderSymbol::factory()->create(['base_currency' => 'BITCOIN', 'quote_currency' => 'USD']);
        $migration = require database_path('migrations/2026_12_08_193910_expand_ctrader_symbol_asset_codes.php');

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_terminal_exchange_preserves_broker_isin_expiry_and_non_currency_asset_identifiers(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $token = 'dt_'.str_repeat('a', 64);
        $link = TerminalLink::factory()->create(['user_id' => $owner->id, 'token_hash' => hash('sha256', $token)]);
        $security = $this->spec('AAPL', ['base_currency' => 'USD', 'isin' => 'US0378331005', 'expiration_at' => 1893456000000]);
        $crypto = $this->spec('BTCUSD', ['base_currency' => 'BITCOIN']);
        $body = ['session_id' => 'generic_terminal_session', 'sequence' => 1, 'observed_at' => now()->getTimestampMs(),
            'account' => ['platform' => $link->platform, 'login' => $link->login, 'server' => $link->server, 'demo' => true,
                'hedged' => true, 'connected' => true, 'trade_allowed' => true, 'currency' => 'EUR'],
            'symbols' => [$security, $crypto], 'positions' => [], 'receipts' => [], 'continuity_ok' => true];

        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $body)->assertOk();

        $sortKeys = static function (array $spec): array {
            ksort($spec);

            return $spec;
        };
        $this->assertSame(array_map($sortKeys, [$security, $crypto]), array_map($sortKeys, TerminalSnapshot::where('terminal_link_id', $link->id)->sole()->symbols));
    }

    public function test_ctrader_import_uses_explicit_asset_identifiers_beyond_three_currency_letters(): void
    {
        $this->freezeTime();
        config(['ctrader.client_id' => 'fake-app', 'ctrader.client_secret' => 'fake-secret', 'ctrader.redirect_uri' => 'https://duplikat.test/callback']);
        $connection = CTraderConnection::factory()->create();
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('connect')->once();
        $client->shouldReceive('close')->once();
        $client->shouldReceive('request')->andReturnUsing(fn (int $type, array $payload): array => match ($type) {
            2149 => ['permissionScope' => 'SCOPE_TRADE', 'ctidTraderAccount' => [['ctidTraderAccountId' => 100, 'isLive' => false]]],
            2102 => ['ctidTraderAccountId' => 100],
            2121 => ['trader' => ['ctidTraderAccountId' => 100, 'accessRights' => 'FULL_ACCESS', 'accountType' => 'HEDGED', 'depositAssetId' => 2]],
            2112 => ['asset' => [['assetId' => 2, 'name' => 'USD'], ['assetId' => 3, 'name' => 'BITCOIN']]],
            2114 => ['symbol' => [['symbolId' => 1, 'symbolName' => 'BTCUSD', 'enabled' => true, 'baseAssetId' => 3, 'quoteAssetId' => 2]]],
            2116 => ['symbol' => [['symbolId' => 1, 'tradingMode' => 'ENABLED', 'lotSize' => 100, 'minVolume' => 1, 'maxVolume' => 1000000, 'stepVolume' => 1, 'digits' => 2]]],
            default => throw new \LogicException('Unexpected cTrader request type'),
        });
        $this->mock(DemoClientFactory::class)->shouldReceive('make')->once()->andReturn($client);
        Http::preventStrayRequests();

        $this->actingAs(User::findOrFail($connection->user_id))->postJson('/api/v1/ctrader/sync')->assertOk()->assertJsonPath('imported', 1);

        $this->assertDatabaseHas('ctrader_symbols', ['name' => 'BTCUSD', 'base_currency' => 'BITCOIN', 'quote_currency' => 'USD']);
        Http::assertNothingSent();
    }

    private function spec(string $name, array $changes = []): array
    {
        return ['name' => $name, 'min_lot_micros' => 10000, 'max_lot_micros' => 100000000, 'lot_step_micros' => 10000,
            'contract_size' => '100', 'digits' => 2, 'base_currency' => 'XAU', 'quote_currency' => 'USD', 'isin' => null, 'expiration_at' => null, ...$changes];
    }

    private function terminal(User $owner, array $spec): TerminalLink
    {
        $link = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $link->id, 'symbols' => [$spec]]);

        return $link;
    }

    /** @return array{TradingAccount, CTraderSymbol} */
    private function ctrader(User $owner, array $spec, ?CTraderConnection $connection = null): array
    {
        $connection ??= CTraderConnection::factory()->create(['user_id' => $owner->id, 'lease_owner' => (string) Str::uuid(), 'lease_expires_at' => now()->addSeconds(30)]);
        $account = TradingAccount::create(['user_id' => $owner->id, 'name' => 'cTrader '.Str::random(8), 'platform' => 'ctrader', 'mode' => 'ctrader_demo',
            'broker' => 'cTrader demo', 'login' => (string) fake()->unique()->numberBetween(1000, 999999), 'account_type' => 'HEDGED', 'ctrader_connection_id' => $connection->id])->refresh();
        $symbol = CTraderSymbol::factory()->create(['trading_account_id' => $account->id, 'digits' => 2, 'min_volume' => 1, 'step_volume' => 1, 'max_volume' => 100000000, ...$spec]);
        app(MasterSources::class)->publish($account, []);

        return [$account, $symbol];
    }

    private function rule(TradingAccount $master, TradingAccount $follower, string $symbol, array $mappings = []): array
    {
        return ['master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'multiplier_bps' => 10000, 'symbols' => [$symbol], 'symbol_mappings' => $mappings];
    }

    private function preview(TradingAccount $master, TradingAccount $follower, string $symbol, array $mappings = []): array
    {
        return ['master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'symbol' => $symbol, 'master_volume_micros' => 100000,
            'multiplier_bps' => 10000, 'fixed_volume_micros' => null, 'symbol_mappings' => $mappings];
    }

    private function catalogUrl(TradingAccount $master, TradingAccount $follower): string
    {
        return '/api/v1/symbol-mappings?master_account_id='.$master->id.'&follower_account_id='.$follower->id;
    }
}
