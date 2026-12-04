<?php

namespace Tests\Feature;

use App\Models\CopyRule;
use App\Models\CTraderCommand;
use App\Models\CTraderConnection;
use App\Models\CTraderCopy;
use App\Models\CTraderSymbol;
use App\Models\TradingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class CTraderMappingApiTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{CTraderConnection, TradingAccount, TradingAccount} */
    private function scenario(): array
    {
        $this->freezeTime();
        $connection = CTraderConnection::factory()->create();
        $accounts = [];
        foreach (['master', 'follower'] as $name) {
            $accounts[] = TradingAccount::create(['user_id' => $connection->user_id, 'ctrader_connection_id' => $connection->id,
                'name' => $name, 'login' => $name, 'platform' => 'ctrader', 'mode' => 'ctrader_demo', 'broker' => 'cTrader demo', 'account_type' => 'HEDGED'])->refresh();
        }
        foreach (['EURUSD' => '1', 'EURUSD.m' => '11'] as $name => $id) {
            CTraderSymbol::factory()->create(['trading_account_id' => $accounts[0]->id, 'broker_symbol_id' => $id, 'name' => $name,
                'digits' => 5, 'base_currency' => 'EUR', 'quote_currency' => 'USD']);
        }
        foreach (['EURUSD' => '2', 'EURUSD.a' => '22', 'EURUSD.b' => '23'] as $name => $id) {
            CTraderSymbol::factory()->create(['trading_account_id' => $accounts[1]->id, 'broker_symbol_id' => $id, 'name' => $name,
                'digits' => 5, 'base_currency' => 'EUR', 'quote_currency' => 'USD']);
        }
        $this->actingAs(User::findOrFail($connection->user_id));

        return [$connection, ...$accounts];
    }

    private function payload(TradingAccount $master, TradingAccount $follower): array
    {
        return ['master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'symbols' => ['EURUSD'], 'multiplier_bps' => 10000,
            'symbol_mappings' => ['EURUSD' => ['master' => 'EURUSD.m', 'follower' => 'EURUSD.a']]];
    }

    public function test_discovery_and_rule_creation_support_explicit_owned_ctrader_aliases(): void
    {
        [, $master, $follower] = $this->scenario();

        $response = $this->getJson('/api/v1/symbol-mappings?master_account_id='.$master->id.'&follower_account_id='.$follower->id)->assertOk();

        $response->assertJsonPath('supported', true)->assertJsonPath('mapping_locked', false)->assertJsonPath('symbols.0.master_symbols.1.name', 'EURUSD.m')
            ->assertJsonPath('symbols.0.follower_symbols.1.contract_size', '100000.00')->assertDontSee('access_token')->assertDontSee('refresh_token');
        $rule = $this->postJson('/api/v1/rules', $this->payload($master, $follower))->assertCreated()->json();
        $this->assertSame(['EURUSD' => ['master' => 'EURUSD.m', 'follower' => 'EURUSD.a']], CopyRule::findOrFail($rule['id'])->symbol_mappings);
        $this->patchJson('/api/v1/rules/'.$rule['id'], ['symbol_mappings' => (object) []])->assertOk()->assertJsonPath('symbol_mappings', null);
        $this->assertDatabaseCount('ctrader_commands', 0);
    }

    public function test_missing_currency_metadata_hides_aliases_and_prevents_saving_them(): void
    {
        [, $master, $follower] = $this->scenario();
        CTraderSymbol::where('trading_account_id', $follower->id)->where('name', '!=', 'EURUSD')->update(['base_currency' => null, 'quote_currency' => null]);

        $response = $this->getJson('/api/v1/symbol-mappings?master_account_id='.$master->id.'&follower_account_id='.$follower->id)->assertOk();

        $response->assertJsonCount(1, 'symbols.0.follower_symbols')->assertJsonPath('symbols.0.follower_symbols.0.name', 'EURUSD');
        $this->postJson('/api/v1/rules', $this->payload($master, $follower))->assertUnprocessable()->assertJsonValidationErrors('symbol_mappings');
        $this->assertDatabaseCount('copy_rules', 0);
    }

    public function test_pair_contract_precision_and_metadata_freshness_are_rechecked_before_saving(): void
    {
        [, $master, $follower] = $this->scenario();
        $target = CTraderSymbol::where('trading_account_id', $follower->id)->where('name', 'EURUSD.a')->sole();
        $target->update(['digits' => 4]);
        $this->postJson('/api/v1/rules', $this->payload($master, $follower))->assertUnprocessable();
        $target->update(['digits' => 5, 'lot_size' => 1000000]);
        $this->postJson('/api/v1/rules', $this->payload($master, $follower))->assertUnprocessable();
        $target->update(['lot_size' => 10000000, 'details_at' => now()->subSeconds(86401)]);
        $this->postJson('/api/v1/rules', $this->payload($master, $follower))->assertUnprocessable();

        $this->assertDatabaseCount('copy_rules', 0);
    }

    public function test_identity_legacy_symbols_keep_the_existing_lot_conversion_path(): void
    {
        [, $master, $follower] = $this->scenario();
        CTraderSymbol::query()->update(['digits' => null, 'base_currency' => null, 'quote_currency' => null]);
        CTraderSymbol::where('trading_account_id', $follower->id)->where('name', 'EURUSD')->update(['lot_size' => 1000000]);
        $data = $this->payload($master, $follower);
        unset($data['symbol_mappings']);

        $this->postJson('/api/v1/rules', $data)->assertCreated()->assertJsonPath('symbol_mappings', null);

        $this->assertDatabaseCount('copy_rules', 1);
    }

    public function test_mapping_discovery_never_crosses_tenants_connections_or_demo_environments(): void
    {
        [, $master, $follower] = $this->scenario();
        $foreign = CTraderSymbol::factory()->create();
        $this->getJson('/api/v1/symbol-mappings?master_account_id='.$master->id.'&follower_account_id='.$foreign->trading_account_id)->assertNotFound();
        $this->postJson('/api/v1/rules', [...$this->payload($master, $follower), 'follower_account_id' => $foreign->trading_account_id])->assertNotFound();
        $otherConnection = CTraderConnection::factory()->create();
        $follower->update(['ctrader_connection_id' => $otherConnection->id]);

        $this->getJson('/api/v1/symbol-mappings?master_account_id='.$master->id.'&follower_account_id='.$follower->id)->assertOk()->assertJsonPath('supported', false);
        $this->postJson('/api/v1/rules', $this->payload($master, $follower))->assertUnprocessable();

        $this->assertDatabaseCount('copy_rules', 0);
    }

    public function test_active_ledgers_and_unknown_commands_lock_mapping_without_blocking_pause_or_unchanged_values(): void
    {
        [$connection, $master, $follower] = $this->scenario();
        $rule = $this->postJson('/api/v1/rules', $this->payload($master, $follower))->assertCreated()->json();
        $copy = CTraderCopy::factory()->create(['user_id' => $connection->user_id, 'copy_rule_id' => $rule['id'], 'status' => 'open']);
        $mapping = ['EURUSD' => ['master' => 'EURUSD.m', 'follower' => 'EURUSD.b']];
        $this->getJson('/api/v1/symbol-mappings?master_account_id='.$master->id.'&follower_account_id='.$follower->id)->assertJsonPath('mapping_locked', true);
        $this->patchJson('/api/v1/rules/'.$rule['id'], ['symbol_mappings' => $mapping])->assertUnprocessable();
        $this->patchJson('/api/v1/rules/'.$rule['id'], ['symbol_mappings' => ['EURUSD' => ['follower' => 'EURUSD.a', 'master' => 'EURUSD.m']], 'multiplier_bps' => 5000])->assertOk();
        $this->patchJson('/api/v1/rules/'.$rule['id'], ['enabled' => false])->assertOk();
        $copy->update(['status' => 'closed']);
        $command = CTraderCommand::factory()->create(['ctrader_copy_id' => $copy->id, 'status' => 'unknown']);
        $this->patchJson('/api/v1/rules/'.$rule['id'], ['symbol_mappings' => $mapping])->assertUnprocessable();
        $command->update(['status' => 'filled']);
        $this->patchJson('/api/v1/rules/'.$rule['id'], ['symbol_mappings' => $mapping])->assertOk();

        $this->assertSame('EURUSD.b', CopyRule::findOrFail($rule['id'])->symbol_mappings['EURUSD']['follower']);
    }

    public function test_schema_rollback_refuses_to_delete_alias_metadata_with_existing_configuration(): void
    {
        [, $master, $follower] = $this->scenario();
        $this->postJson('/api/v1/rules', $this->payload($master, $follower))->assertCreated();
        $migration = require database_path('migrations/2026_12_04_162403_add_ctrader_symbol_mapping_metadata.php');

        $this->expectException(RuntimeException::class);
        $migration->down();
    }
}
