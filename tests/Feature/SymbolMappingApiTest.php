<?php

namespace Tests\Feature;

use App\Models\CopyRule;
use App\Models\TerminalCommand;
use App\Models\TerminalCopy;
use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Models\TradingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SymbolMappingApiTest extends TestCase
{
    use RefreshDatabase;

    private function spec(string $name, string $base = 'EUR'): array
    {
        return ['name' => $name, 'min_lot_micros' => 10000, 'max_lot_micros' => 100000000, 'lot_step_micros' => 10000,
            'contract_size' => '100000', 'digits' => 5, 'base_currency' => $base, 'quote_currency' => 'USD'];
    }

    /** @return array{User, TerminalLink, TerminalLink} */
    private function scenario(): array
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $master = TerminalLink::factory()->online()->create(['user_id' => $owner->id, 'platform' => 'mt4']);
        $follower = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $master->id,
            'symbols' => [$this->spec('EURUSD'), $this->spec('EURUSD.m'), $this->spec('GBPUSD', 'GBP')]]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $follower->id,
            'symbols' => [$this->spec('EURUSD'), $this->spec('EURUSD.a'), $this->spec('EURUSD.b'), $this->spec('GBPUSD', 'GBP')]]);
        $this->actingAs($owner);

        return [$owner, $master, $follower];
    }

    private function data(TerminalLink $master, TerminalLink $follower): array
    {
        return ['master_account_id' => $master->trading_account_id, 'follower_account_id' => $follower->trading_account_id,
            'multiplier_bps' => 10000, 'symbols' => ['EURUSD'], 'symbol_mappings' => ['EURUSD' => ['master' => 'EURUSD.m', 'follower' => 'EURUSD.a']]];
    }

    public function test_discovery_requires_authentication_and_owned_accounts_and_returns_only_safe_specs(): void
    {
        $this->getJson('/api/v1/symbol-mappings')->assertUnauthorized();
        [, $master, $follower] = $this->scenario();
        $this->getJson('/api/v1/symbol-mappings')->assertUnprocessable();
        $foreign = TerminalLink::factory()->online()->create();
        $this->getJson('/api/v1/symbol-mappings?master_account_id='.$master->trading_account_id.'&follower_account_id='.$foreign->trading_account_id)->assertNotFound();

        $response = $this->getJson('/api/v1/symbol-mappings?master_account_id='.$master->trading_account_id.'&follower_account_id='.$follower->trading_account_id)->assertOk();

        $response->assertJsonPath('supported', true)->assertJsonPath('mapping_locked', false)->assertJsonPath('symbols.0.master_symbols.1.name', 'EURUSD.m');
        $this->assertSame(['name', 'base_currency', 'quote_currency', 'contract_size', 'digits', 'isin', 'expiration_at'], array_keys($response->json('symbols.0.follower_symbols.1')));
        $response->assertDontSee('token_hash')->assertDontSee('session_id')->assertDontSee('positions');
    }

    public function test_explicit_alias_pairs_are_persisted_and_can_be_reset_to_identity(): void
    {
        [, $master, $follower] = $this->scenario();
        $rule = $this->postJson('/api/v1/rules', $this->data($master, $follower))->assertCreated()->json();

        $this->assertSame(['EURUSD' => ['master' => 'EURUSD.m', 'follower' => 'EURUSD.a']], CopyRule::findOrFail($rule['id'])->symbol_mappings);
        $this->patchJson('/api/v1/rules/'.$rule['id'], ['symbols' => ['GBPUSD']])->assertOk()->assertJsonPath('symbol_mappings.EURUSD.master', 'EURUSD.m');
        $this->patchJson('/api/v1/rules/'.$rule['id'], ['symbol_mappings' => (object) []])->assertOk()->assertJsonPath('symbol_mappings', null);
        $this->assertNull(CopyRule::findOrFail($rule['id'])->symbol_mappings);
    }

    public static function invalidMappings(): array
    {
        return ['wrong family' => [['EURUSD' => ['master' => 'EURUSD', 'follower' => 'GBPUSD']]],
            'unknown family' => [['XAUUSD' => ['master' => 'XAUUSD', 'follower' => 'XAUUSD.a']]],
            'delimiter injection' => [['EURUSD' => ['master' => 'EURUSD', 'follower' => 'EURUSD|buy']]],
            'missing target' => [['EURUSD' => ['master' => 'EURUSD']]],
            'unknown nested property' => [['EURUSD' => ['master' => 'EURUSD', 'follower' => 'EURUSD.a', 'volume' => 10]]]];
    }

    #[DataProvider('invalidMappings')]
    public function test_invalid_mapping_shapes_and_cross_family_names_do_not_create_rules(array $mapping): void
    {
        [, $master, $follower] = $this->scenario();

        $this->postJson('/api/v1/rules', [...$this->data($master, $follower), 'symbol_mappings' => $mapping])->assertUnprocessable();

        $this->assertDatabaseCount('copy_rules', 0);
        $this->assertDatabaseCount('terminal_commands', 0);
    }

    public function test_aliases_without_currency_proof_are_not_advertised_or_accepted(): void
    {
        [, $master, $follower] = $this->scenario();
        $spec = $this->spec('EURUSD.a');
        unset($spec['base_currency'], $spec['quote_currency']);
        $follower->snapshot->update(['symbols' => [$spec]]);

        $this->getJson('/api/v1/symbol-mappings?master_account_id='.$master->trading_account_id.'&follower_account_id='.$follower->trading_account_id)
            ->assertOk()->assertJsonPath('symbols.0.follower_symbols', []);
        $this->postJson('/api/v1/rules', $this->data($master, $follower))->assertUnprocessable()->assertJsonValidationErrors('symbol_mappings');

        $this->assertDatabaseCount('copy_rules', 0);
    }

    public function test_active_copy_bindings_lock_only_effective_mapping_changes(): void
    {
        [$owner, $master, $follower] = $this->scenario();
        $rule = $this->postJson('/api/v1/rules', $this->data($master, $follower))->assertCreated()->json();
        $copy = TerminalCopy::factory()->create(['user_id' => $owner->id, 'copy_rule_id' => $rule['id'], 'symbol' => 'EURUSD.m', 'target_symbol' => 'EURUSD.a', 'status' => 'open']);

        $this->getJson('/api/v1/symbol-mappings?master_account_id='.$master->trading_account_id.'&follower_account_id='.$follower->trading_account_id)->assertOk()->assertJsonPath('mapping_locked', true);
        $this->patchJson('/api/v1/rules/'.$rule['id'], ['symbol_mappings' => ['EURUSD' => ['master' => 'EURUSD.m', 'follower' => 'EURUSD.b']]])->assertUnprocessable()->assertJsonValidationErrors('symbol_mappings');
        $this->patchJson('/api/v1/rules/'.$rule['id'], ['symbol_mappings' => ['EURUSD' => ['follower' => 'EURUSD.a', 'master' => 'EURUSD.m']], 'multiplier_bps' => 5000])->assertOk();
        $this->patchJson('/api/v1/rules/'.$rule['id'], ['enabled' => false])->assertOk();

        $this->assertDatabaseHas('terminal_copies', ['id' => $copy->id, 'target_symbol' => 'EURUSD.a', 'status' => 'open']);
        $this->assertSame('EURUSD.a', CopyRule::findOrFail($rule['id'])->symbol_mappings['EURUSD']['follower']);
    }

    public function test_unresolved_commands_prevent_mapping_changes_even_when_the_copy_has_a_finished_status(): void
    {
        [$owner, $master, $follower] = $this->scenario();
        $rule = $this->postJson('/api/v1/rules', $this->data($master, $follower))->assertCreated()->json();
        $copy = TerminalCopy::factory()->create(['user_id' => $owner->id, 'copy_rule_id' => $rule['id'], 'status' => 'ignored']);
        $command = TerminalCommand::factory()->create(['user_id' => $owner->id, 'terminal_copy_id' => $copy->id, 'terminal_link_id' => $follower->id, 'status' => 'unknown']);
        $mapping = ['EURUSD' => ['master' => 'EURUSD.m', 'follower' => 'EURUSD.b']];

        $this->patchJson('/api/v1/rules/'.$rule['id'], ['symbol_mappings' => $mapping])->assertUnprocessable();
        $command->update(['status' => 'filled']);
        $this->patchJson('/api/v1/rules/'.$rule['id'], ['symbol_mappings' => $mapping])->assertOk();

        $this->assertSame('EURUSD.b', CopyRule::findOrFail($rule['id'])->symbol_mappings['EURUSD']['follower']);
    }

    public function test_paper_accounts_keep_identity_symbols_and_cannot_accept_alias_configuration(): void
    {
        [$owner] = $this->scenario();
        $master = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Paper master', 'platform' => 'paper', 'broker' => 'Paper', 'login' => '1']);
        $follower = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Paper follower', 'platform' => 'paper', 'broker' => 'Paper', 'login' => '2']);
        $data = ['master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'multiplier_bps' => 10000, 'symbols' => ['EURUSD']];

        $this->getJson('/api/v1/symbol-mappings?master_account_id='.$master->id.'&follower_account_id='.$follower->id)->assertOk()->assertJsonPath('supported', false);
        $this->postJson('/api/v1/rules', [...$data, 'symbol_mappings' => ['EURUSD' => ['master' => 'EURUSD', 'follower' => 'EURUSD.a']]])->assertUnprocessable();
        $this->postJson('/api/v1/rules', $data)->assertCreated()->assertJsonPath('symbol_mappings', null);
    }

    public function test_schema_rollback_refuses_to_erase_an_existing_alias_binding(): void
    {
        [, $master, $follower] = $this->scenario();
        $this->postJson('/api/v1/rules', $this->data($master, $follower))->assertCreated();
        $migration = require database_path('migrations/2026_12_04_132824_add_terminal_symbol_mappings.php');

        $this->expectException(RuntimeException::class);
        $migration->down();
    }
}
