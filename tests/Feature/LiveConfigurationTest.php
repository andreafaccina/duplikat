<?php

namespace Tests\Feature;

use App\Models\CopyRule;
use App\Models\CTraderConnection;
use App\Models\CTraderSymbol;
use App\Models\FinancialDeal;
use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\FinancialLedger;
use App\Trading\EconomicSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class LiveConfigurationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
    }

    private function terminals(): array
    {
        $owner = User::factory()->create();
        $accounts = [];
        foreach (['master', 'follower'] as $name) {
            $link = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
            $link->account->update(['mode' => 'terminal_live']);
            TerminalSnapshot::factory()->create(['terminal_link_id' => $link->id, 'symbols' => [['name' => 'EURUSD', 'min_lot_micros' => 10000,
                'max_lot_micros' => 100000000, 'lot_step_micros' => 10000, 'contract_size' => '100000', 'digits' => 5, 'base_currency' => 'EUR', 'quote_currency' => 'USD']],
                'account_state' => ['platform' => 'mt5', 'login' => $link->login, 'server' => $link->server, 'demo' => false, 'live_opt_in' => true,
                    'hedged' => true, 'connected' => true, 'trade_allowed' => true, 'currency' => 'EUR']]);
            $accounts[] = $link->account->fresh();
        }
        $this->actingAs($owner);

        return [$owner, ...$accounts];
    }

    private function body(TradingAccount $master, TradingAccount $follower): array
    {
        return ['master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'multiplier_bps' => 10000, 'symbols' => ['EURUSD']];
    }

    private function preview(TradingAccount $master, TradingAccount $follower): array
    {
        return ['master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'symbol' => 'EURUSD', 'master_volume_micros' => 100000, 'multiplier_bps' => 10000, 'fixed_volume_micros' => null];
    }

    public function test_live_configuration_mapping_and_preview_are_disabled_by_default_and_require_the_same_environment(): void
    {
        [$owner, $master, $follower] = $this->terminals();
        config(['trading.live_enabled' => false]);
        $this->postJson('/api/v1/rules', $this->body($master, $follower))->assertUnprocessable();
        $this->getJson('/api/v1/symbol-mappings?master_account_id='.$master->id.'&follower_account_id='.$follower->id)->assertOk()->assertJsonPath('supported', false);
        $this->postJson('/api/v1/rule-volume-preview', $this->preview($master, $follower))->assertOk()->assertJsonPath('state', 'unavailable')->assertJsonPath('detail_code', 'unsupported_pair');
        config(['trading.live_enabled' => true]);
        $follower->update(['mode' => 'terminal_demo']);
        $this->postJson('/api/v1/rules', $this->body($master, $follower))->assertUnprocessable();
        $this->postJson('/api/v1/rule-volume-preview', $this->preview($master, $follower))->assertOk()->assertJsonPath('state', 'unavailable');
        $this->assertDatabaseCount('copy_rules', 0);
        Http::assertNothingSent();
    }

    public function test_authorized_live_terminal_pairs_support_configuration_discovery_and_exact_preview_but_remain_tenant_scoped(): void
    {
        [, $master, $follower] = $this->terminals();
        config(['trading.live_enabled' => true]);
        $this->postJson('/api/v1/rules', $this->body($master, $follower))->assertCreated();
        $this->getJson('/api/v1/symbol-mappings?master_account_id='.$master->id.'&follower_account_id='.$follower->id)->assertOk()->assertJsonPath('supported', true);
        $this->postJson('/api/v1/rule-volume-preview', $this->preview($master, $follower))->assertOk()->assertJsonPath('state', 'calculated')->assertJsonPath('volume.rounded', '0.100000');
        $foreign = TerminalLink::factory()->online()->create()->account;
        $this->postJson('/api/v1/rule-volume-preview', $this->preview($master, $foreign))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_server_revocation_still_allows_only_a_pure_rule_pause_without_other_configuration_changes(): void
    {
        [$owner, $master, $follower] = $this->terminals();
        config(['trading.live_enabled' => false]);
        $rule = CopyRule::create([...$this->body($master, $follower), 'user_id' => $owner->id, 'enabled' => true]);
        $this->patchJson('/api/v1/rules/'.$rule->id, ['enabled' => false, 'fixed_volume_micros' => 10000])->assertUnprocessable();
        $this->patchJson('/api/v1/rules/'.$rule->id, ['enabled' => false])->assertOk()->assertJsonPath('enabled', false);
        $this->patchJson('/api/v1/rules/'.$rule->id, ['enabled' => true])->assertUnprocessable();
        $this->assertFalse($rule->fresh()->enabled);
    }

    public function test_live_ctrader_catalogs_require_a_connection_bound_to_the_same_environment(): void
    {
        [$owner, $master, $follower] = $this->terminals();
        $connection = CTraderConnection::factory()->create(['user_id' => $owner->id, 'environment' => 'live']);
        foreach ([$master, $follower] as $account) {
            $account->update(['platform' => 'ctrader', 'mode' => 'ctrader_live', 'ctrader_connection_id' => $connection->id]);
            CTraderSymbol::factory()->create(['trading_account_id' => $account->id, 'name' => 'EURUSD', 'base_currency' => 'EUR', 'quote_currency' => 'USD', 'digits' => 5]);
        }
        config(['trading.live_enabled' => true]);
        $this->postJson('/api/v1/rule-volume-preview', $this->preview($master, $follower))->assertOk()->assertJsonPath('state', 'calculated');
        $connection->update(['environment' => 'demo']);
        $this->postJson('/api/v1/rules', $this->body($master, $follower))->assertUnprocessable();
        $this->getJson('/api/v1/symbol-mappings?master_account_id='.$master->id.'&follower_account_id='.$follower->id)->assertOk()->assertJsonPath('supported', false);
        $this->postJson('/api/v1/rule-volume-preview', $this->preview($master, $follower))->assertOk()->assertJsonPath('state', 'unavailable')->assertJsonPath('detail_code', 'connection_unavailable');
    }

    public function test_live_ingestion_requires_the_gate_but_existing_financial_history_remains_readable_when_disabled(): void
    {
        [$owner, $master] = $this->terminals();
        FinancialDeal::factory()->create(['trading_account_id' => $master->id, 'user_id' => $owner->id]);
        config(['trading.live_enabled' => false]);
        try {
            app(FinancialLedger::class)->coverage($master, 'mt5', now()->subHour()->toISOString(), now()->toISOString(), true, 'complete');
            $this->fail('Live ingestion requires server authorization.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Financial history requires a verified broker account.', $exception->getMessage());
        }
        $this->getJson('/api/v1/economic-reports/summary')->assertOk()->assertJsonPath('currencies.0.net_profit', '9.00000000');
        $this->assertDatabaseCount('financial_sync_windows', 0);
    }

    public function test_live_snapshots_and_setup_guide_are_separated_from_demo_while_disabled_connections_remain_visible(): void
    {
        [$owner, $master] = $this->terminals();
        $snapshot = ['source' => 'terminal_broker', 'account_id' => (string) $master->id, 'currency' => 'EUR', 'observed_at' => now()->toISOString(),
            'balance' => '1000', 'equity' => '1000', 'margin_used' => '0', 'free_margin' => '1000', 'unrealized_pnl' => '0'];
        config(['trading.live_enabled' => true]);
        $this->assertTrue(app(EconomicSnapshot::class)->valid($master, $snapshot));
        $this->getJson('/api/v1/setup-guide?source=terminals&environment=live')->assertOk()->assertJsonPath('environment', 'live')->assertJsonPath('steps.2.status', 'complete');
        $this->getJson('/api/v1/setup-guide?source=terminals')->assertOk()->assertJsonPath('environment', 'demo')->assertJsonPath('steps.2.status', 'pending');
        CTraderConnection::factory()->create(['user_id' => $owner->id, 'environment' => 'demo']);
        CTraderConnection::factory()->create(['user_id' => $owner->id, 'environment' => 'live']);
        config(['trading.live_enabled' => false]);
        $this->assertFalse(app(EconomicSnapshot::class)->valid($master, $snapshot));
        $this->getJson('/api/v1/setup-guide?source=terminals&environment=live')->assertOk()->assertJsonPath('steps.2.status', 'attention')->assertJsonPath('steps.2.detail_code', 'trading_live_disabled');
        $monitoring = $this->getJson('/api/v1/monitoring')->assertOk();
        $this->assertSame(['Connessione cTrader demo', 'Connessione cTrader live'], array_values(array_map(fn (array $item): string => $item['name'], array_filter($monitoring->json('connections'), fn (array $item): bool => $item['kind'] === 'ctrader'))));
    }

    public function test_portable_templates_remain_available_without_authorizing_the_application_to_live_accounts(): void
    {
        [, $master, $follower] = $this->terminals();
        config(['trading.live_enabled' => false]);
        $this->postJson('/api/v1/rule-templates', ['name' => 'Impostazioni personali', 'symbols' => ['EURUSD'], 'multiplier_bps' => 10000, 'fixed_volume_micros' => null, 'opening_policy' => null, 'risk_policy' => null])->assertCreated();
        $this->postJson('/api/v1/rules', $this->body($master, $follower))->assertUnprocessable();
        $this->assertDatabaseCount('copy_rule_templates', 1);
        $this->assertDatabaseCount('copy_rules', 0);
    }
}
