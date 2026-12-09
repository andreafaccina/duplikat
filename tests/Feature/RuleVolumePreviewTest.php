<?php

namespace Tests\Feature;

use App\Models\CTraderConnection;
use App\Models\CTraderSymbol;
use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Models\TradingAccount;
use App\Models\User;
use App\Trading\CTrader\DemoClientFactory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RuleVolumePreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_paper_returns_an_exact_private_dto_without_a_broker_maximum(): void
    {
        [$owner, $master, $follower] = $this->scenario('paper');

        $this->actingAs($owner)->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson([
                'generated_at' => '2026-12-07T10:00:00+00:00', 'source' => 'paper', 'state' => 'calculated', 'detail_code' => null,
                'symbol' => ['canonical' => 'EURUSD', 'master' => 'EURUSD', 'follower' => 'EURUSD'], 'specifications_as_of' => null,
                'volume' => ['unit' => 'lots', 'requested' => '0.185184', 'rounded' => '0.180000', 'minimum' => '0.010000', 'step' => '0.010000',
                    'maximum' => null, 'account_order_limit' => '1.000000', 'lots_truncated' => false,
                    'native' => ['unit' => 'micro_lots', 'source' => '123456', 'requested' => '185184', 'rounded' => '180000', 'minimum' => '10000', 'step' => '10000', 'maximum' => null]],
            ]);
    }

    public function test_terminal_aliases_use_snapshot_steps_and_a_distinct_broker_maximum(): void
    {
        [$owner, $master, $follower, $source, $target] = $this->scenario('terminals');
        $source->snapshot->update(['symbols' => [$this->spec('EURUSD.m')], 'observed_at' => now()->subSeconds(5)]);
        $target->snapshot->update(['symbols' => [$this->spec('EURUSD.a', ['lot_step_micros' => 25000, 'max_lot_micros' => 100000])], 'observed_at' => now()->subSeconds(10)]);

        $this->actingAs($owner)->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower, ['symbol_mappings' => ['EURUSD' => ['master' => 'EURUSD.m', 'follower' => 'EURUSD.a']]]))
            ->assertOk()->assertJsonPath('source', 'terminals')->assertJsonPath('state', 'calculated')->assertJsonPath('detail_code', 'above_maximum_volume')
            ->assertJsonPath('symbol.master', 'EURUSD.m')->assertJsonPath('symbol.follower', 'EURUSD.a')->assertJsonPath('volume.rounded', '0.175000')
            ->assertJsonPath('volume.step', '0.025000')->assertJsonPath('volume.maximum', '0.100000')->assertJsonPath('volume.account_order_limit', '1.000000')
            ->assertJsonPath('specifications_as_of', '2026-12-07T09:59:50+00:00');
    }

    public function test_ctrader_uses_native_cents_and_the_two_current_lot_sizes(): void
    {
        [$owner, $master, $follower, $source, $target] = $this->scenario('ctrader');
        $source->update(['details_at' => now()->subSeconds(5)]);
        $target->update(['details_at' => now()->subSeconds(10)]);

        $this->actingAs($owner)->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower))->assertOk()
            ->assertJsonPath('state', 'calculated')->assertJsonPath('specifications_as_of', '2026-12-07T09:59:50+00:00')
            ->assertJsonPath('volume.requested', '0.185184')->assertJsonPath('volume.rounded', '0.185000')->assertJsonPath('volume.minimum', '0.005000')
            ->assertJsonPath('volume.step', '0.005000')->assertJsonPath('volume.maximum', '50.000000')->assertJsonPath('volume.lots_truncated', false)
            ->assertJsonPath('volume.native', ['unit' => 'ctrader_cents', 'source' => '1234560', 'requested' => '3703680', 'rounded' => '3700000', 'minimum' => '100000', 'step' => '100000', 'maximum' => '1000000000']);
    }

    #[DataProvider('sources')]
    public function test_only_safe_local_columns_are_read_and_no_operational_state_is_written(string $kind): void
    {
        [$owner, $master, $follower] = $this->scenario($kind);
        if ($kind === 'ctrader') {
            DB::table('ctrader_connections')->update(['access_token' => 'PRIVATE_INVALID_ENCRYPTION', 'refresh_token' => 'PRIVATE_REFRESH']);
        }
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $this->mock(DemoClientFactory::class)->shouldNotReceive('make');
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $response = $this->actingAs($owner)->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower))->assertOk()->assertJsonPath('state', 'calculated');

        $this->assertLessThanOrEqual(6, count($queries));
        foreach ($queries as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|create|drop|alter|replace|truncate|vacuum)\b/i', $query);
        }
        $sql = strtolower(implode("\n", $queries));
        foreach (['positions', 'account_state', 'access_token', 'refresh_token', 'token_hash', 'session_id', 'lease_owner', 'broker_account_id', 'billing_', 'trade_events', 'copy_rules', 'audit_entries', 'commands'] as $private) {
            $this->assertStringNotContainsString($private, $sql);
        }
        $response->assertDontSee('PRIVATE_')->assertDontSee('password')->assertDontSee('login')->assertDontSee('allowed');
        foreach (['trade_events', 'copy_executions', 'paper_positions', 'terminal_commands', 'ctrader_commands', 'billing_usages', 'jobs', 'audit_entries', 'copy_rules'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Queue::assertNothingPushed();
    }

    public static function sources(): array
    {
        return [['paper'], ['terminals'], ['ctrader']];
    }

    public function test_authentication_ownership_revocation_and_csrf_protect_the_endpoint(): void
    {
        [$owner, $master, $follower] = $this->scenario('paper');
        $this->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower))->assertUnauthorized();
        $foreign = TradingAccount::create([...$this->account('Foreign'), 'user_id' => User::factory()->create()->id]);
        $this->actingAs($owner)->postJson('/api/v1/rule-volume-preview', $this->body($master, $foreign))->assertNotFound();
        $this->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower, ['follower_account_id' => PHP_INT_MAX]))->assertNotFound();
        $environment = $this->app->environment();
        $this->app->detectEnvironment(fn (): string => 'local');
        try {
            $this->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower))->assertStatus(419);
        } finally {
            $this->app->detectEnvironment(fn (): string => $environment);
        }
        $this->withSession(['auth.version' => 0]);
        $owner->forceFill(['auth_version' => 1])->save();
        $this->actingAs($owner->fresh())->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower))->assertUnauthorized();
    }

    #[DataProvider('equivalentIds')]
    public function test_distinct_accounts_are_checked_after_numeric_identifier_normalization(bool $masterString, string $followerPrefix, bool $followerString): void
    {
        [$owner, $master, $follower] = $this->scenario('paper');
        $masterId = $masterString ? (string) $master->id : $master->id;
        $followerId = $followerString ? $followerPrefix.$master->id : $master->id;

        $this->actingAs($owner)->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower, ['master_account_id' => $masterId, 'follower_account_id' => $followerId]))
            ->assertUnprocessable()->assertJsonValidationErrors('follower_account_id');
    }

    public static function equivalentIds(): array
    {
        return [[false, '', true], [true, '', false], [false, '+', true]];
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_types_ranges_and_symbols_return_422(string $field, mixed $value): void
    {
        [$owner, $master, $follower] = $this->scenario('paper');

        $this->actingAs($owner)->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower, [$field => $value]), [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public static function invalidInputs(): array
    {
        return [['master_account_id', true], ['master_account_id', 1.0], ['follower_account_id', false], ['follower_account_id', 2.0],
            ['master_volume_micros', true], ['master_volume_micros', 100000.0], ['multiplier_bps', true], ['multiplier_bps', 10000.0],
            ['fixed_volume_micros', false], ['fixed_volume_micros', 10000.0], ['master_volume_micros', 0], ['master_volume_micros', 100000001],
            ['multiplier_bps', 0], ['multiplier_bps', 100001], ['fixed_volume_micros', 0], ['fixed_volume_micros', 100000001],
            ['master_volume_micros', '1e4'], ['fixed_volume_micros', []], ['symbol', 'XAUUSD|buy'], ['symbol', ['EURUSD']]];
    }

    public function test_required_fields_unknown_keys_and_cross_family_mapping_are_rejected(): void
    {
        [$owner, $master, $follower] = $this->scenario('paper');
        $this->actingAs($owner)->postJson('/api/v1/rule-volume-preview', [])->assertUnprocessable()
            ->assertJsonValidationErrors(['master_account_id', 'follower_account_id', 'symbol', 'master_volume_micros', 'multiplier_bps', 'fixed_volume_micros']);
        $this->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower, ['enabled' => true]))->assertUnprocessable()
            ->assertJsonPath('errors.preview.0', 'Invia soltanto conti, simbolo e impostazioni del volume da confrontare.');
        $this->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower, ['symbol_mappings' => ['EURUSD' => ['master' => 'EURUSD', 'follower' => 'GBPUSD']]]))
            ->assertUnprocessable()->assertJsonValidationErrors('symbol_mappings');
        $this->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower, ['symbol_mappings' => ['EURUSD' => ['master' => 'EURUSD', 'follower' => 'EURUSD.a', 'positions' => []]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('symbol_mappings.EURUSD');
    }

    #[DataProvider('metadataProblems')]
    public function test_metadata_problems_and_freshness_boundaries_have_controlled_results(string $kind, string $problem, ?string $detail): void
    {
        [$owner, $master, $follower, $source, $target, $connection] = $this->scenario($kind);
        if ($kind === 'terminals') {
            match ($problem) {
                'revoked' => $target->update(['status' => 'revoked']), 'missing' => $target->snapshot->delete(),
                'stale' => $target->snapshot->update(['observed_at' => now()->subSeconds(31)]), 'future' => $target->snapshot->update(['observed_at' => now()->addSecond()]),
                'boundary' => $target->snapshot->update(['observed_at' => now()->subSeconds(30)]),
                'zero step' => $target->snapshot->update(['symbols' => [$this->spec('EURUSD', ['lot_step_micros' => 0])]]),
                'mismatch' => $target->snapshot->update(['symbols' => [$this->spec('EURUSD', ['contract_size' => '10000'])]]),
                'wrong case' => $target->snapshot->update(['symbols' => [$this->spec('eurusd')]]),
            };
        } else {
            match ($problem) {
                'revoked' => $connection->update(['status' => 'revoked']), 'missing' => $target->delete(),
                'stale' => $target->update(['details_at' => now()->subSeconds(86401)]), 'future' => $target->update(['details_at' => now()->addSecond()]),
                'boundary' => $target->update(['details_at' => now()->subSeconds(86400)]), 'zero step' => $target->update(['step_volume' => 0]),
                'zero lot' => $source->update(['lot_size' => 0]), 'mismatch' => $target->update(['quote_currency' => 'EUR']),
                'disabled' => $target->update(['enabled' => false]), 'netted' => $follower->update(['account_type' => 'NETTED']),
            };
        }

        $this->actingAs($owner)->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower))->assertOk()
            ->assertJsonPath('state', $detail === null ? 'calculated' : 'unavailable')->assertJsonPath('detail_code', $detail);
    }

    public static function metadataProblems(): array
    {
        return [['terminals', 'revoked', 'connection_unavailable'], ['terminals', 'missing', 'specifications_unavailable'],
            ['terminals', 'stale', 'specifications_stale'], ['terminals', 'future', 'specifications_stale'], ['terminals', 'boundary', null],
            ['terminals', 'zero step', 'invalid_symbol_specifications'], ['terminals', 'mismatch', 'mapping_mismatch'], ['terminals', 'wrong case', 'specifications_unavailable'],
            ['ctrader', 'revoked', 'connection_unavailable'], ['ctrader', 'missing', 'specifications_unavailable'], ['ctrader', 'stale', 'specifications_stale'],
            ['ctrader', 'future', 'specifications_stale'], ['ctrader', 'boundary', null], ['ctrader', 'zero step', 'invalid_symbol_specifications'],
            ['ctrader', 'zero lot', 'invalid_symbol_specifications'], ['ctrader', 'mismatch', 'mapping_mismatch'], ['ctrader', 'disabled', 'specifications_unavailable'], ['ctrader', 'netted', 'unsupported_pair']];
    }

    public function test_ctrader_selects_the_exact_alias_even_when_another_case_variant_is_returned_first(): void
    {
        [$owner, $master, $follower, $source, $target] = $this->scenario('ctrader');
        $source->update(['name' => 'EURUSD.A']);
        $target->update(['name' => 'EURUSD.A', 'step_volume' => 0]);
        CTraderSymbol::factory()->create(['trading_account_id' => $follower->id, 'broker_symbol_id' => '2', 'name' => 'EURUSD.a', 'digits' => 5, 'base_currency' => 'EUR', 'quote_currency' => 'USD']);

        $this->actingAs($owner)->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower, ['symbol_mappings' => ['EURUSD' => ['master' => 'EURUSD.A', 'follower' => 'EURUSD.a']]]))
            ->assertOk()->assertJsonPath('state', 'calculated')->assertJsonPath('symbol.master', 'EURUSD.A')->assertJsonPath('symbol.follower', 'EURUSD.a');
    }

    #[DataProvider('precisionExamples')]
    public function test_ctrader_preserves_fractional_native_precision_and_the_existing_static_order_floor(int $sample, int $bps, int $minimum, int $maximum, string $native): void
    {
        [$owner, $master, $follower, $source, $target] = $this->scenario('ctrader');
        $source->update(['lot_size' => 3000000]);
        $target->update(['lot_size' => 3000000, 'min_volume' => $minimum, 'step_volume' => 1, 'max_volume' => $maximum]);
        $follower->update(['max_order_micros' => 10000]);

        $this->actingAs($owner)->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower, ['master_volume_micros' => $sample, 'multiplier_bps' => $bps]))
            ->assertOk()->assertJsonPath('state', 'calculated')->assertJsonPath('detail_code', null)->assertJsonPath('volume.native.rounded', $native)
            ->assertJsonPath('volume.rounded', '0.010000')->assertJsonPath('volume.step', '0.000000')->assertJsonPath('volume.native.step', '1')->assertJsonPath('volume.lots_truncated', true);
    }

    public static function precisionExamples(): array
    {
        return ['fractional rounded quantity' => [3334, 29996, 1, 1000000000, '30001'], 'fractional step only' => [10000, 10000, 3, 3000000, '30000']];
    }

    #[DataProvider('unrepresentableSamples')]
    public function test_nonrepresentable_or_oversized_master_quantities_are_controlled(int $lotSize, int $sample, ?int $fixed): void
    {
        [$owner, $master, $follower, $source] = $this->scenario('ctrader');
        $source->update(['lot_size' => $lotSize]);

        $this->actingAs($owner)->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower, ['master_volume_micros' => $sample, 'fixed_volume_micros' => $fixed]))
            ->assertOk()->assertJsonPath('state', 'unavailable')->assertJsonPath('detail_code', 'master_volume_not_representable')->assertJsonPath('volume', null);
    }

    public static function unrepresentableSamples(): array
    {
        return ['ratio' => [3, 1, null], 'fixed' => [3, 1, 100000], 'PHP integer overflow' => [PHP_INT_MAX, 100000000, null]];
    }

    public function test_target_quantities_above_php_integer_range_remain_exact_strings(): void
    {
        [$owner, $master, $follower, , $target] = $this->scenario('ctrader');
        $target->update(['lot_size' => PHP_INT_MAX, 'min_volume' => 1, 'step_volume' => 1, 'max_volume' => PHP_INT_MAX]);

        $this->actingAs($owner)->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower, ['master_volume_micros' => 1000000, 'multiplier_bps' => 100000]))
            ->assertOk()->assertJsonPath('state', 'calculated')->assertJsonPath('detail_code', 'above_maximum_volume')
            ->assertJsonPath('volume.requested', '10.000000')->assertJsonPath('volume.native.requested', '92233720368547758070');
    }

    #[DataProvider('staticBounds')]
    public function test_static_bounds_describe_a_calculation_without_declaring_a_trade_allowed(int $sample, int $bps, ?string $detail): void
    {
        [$owner, $master, $follower] = $this->scenario('paper');

        $response = $this->actingAs($owner)->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower, ['master_volume_micros' => $sample, 'multiplier_bps' => $bps]));

        $response->assertOk()->assertJsonPath('state', 'calculated')->assertJsonPath('detail_code', $detail);
        $this->assertArrayNotHasKey('allowed', $response->json());
        $this->assertArrayNotHasKey('can_copy', $response->json());
    }

    public static function staticBounds(): array
    {
        return ['below minimum' => [1, 1, 'below_minimum_volume'], 'at order maximum' => [1000000, 10000, null], 'above order maximum' => [1010000, 10000, 'max_order_exceeded']];
    }

    public function test_fixed_draft_sizing_and_static_examples_ignore_operational_pauses_and_exposure_caps(): void
    {
        [$owner, $master, $follower] = $this->scenario('paper');
        $owner->forceFill(['copy_paused' => true, 'admin_copy_paused' => true])->save();
        $master->update(['status' => 'paused']);
        $follower->update(['status' => 'paused', 'max_open_positions' => 1, 'max_symbol_exposure_micros' => 10000, 'max_exposure_micros' => 10000]);

        $this->actingAs($owner)->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower, ['master_volume_micros' => 1, 'multiplier_bps' => 100000, 'fixed_volume_micros' => 123456]))
            ->assertOk()->assertJsonPath('state', 'calculated')->assertJsonPath('detail_code', null)
            ->assertJsonPath('volume.requested', '0.123456')->assertJsonPath('volume.rounded', '0.120000');
    }

    public function test_mixed_environments_and_paper_aliases_are_unavailable(): void
    {
        [$owner, $master, $follower] = $this->scenario('paper');
        $this->actingAs($owner)->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower, ['symbol_mappings' => ['EURUSD' => ['master' => 'EURUSD.m', 'follower' => 'EURUSD.a']]]))
            ->assertOk()->assertJsonPath('detail_code', 'mapping_mismatch')->assertJsonPath('volume', null);
        $follower->update(['mode' => 'terminal_pending']);
        $this->postJson('/api/v1/rule-volume-preview', $this->body($master, $follower))->assertOk()->assertJsonPath('source', null)->assertJsonPath('detail_code', 'unsupported_pair');
    }

    private function scenario(string $kind): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07T10:00:00Z'));
        $owner = User::factory()->create();
        if ($kind === 'terminals') {
            $source = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
            $target = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
            TerminalSnapshot::factory()->create(['terminal_link_id' => $source->id]);
            TerminalSnapshot::factory()->create(['terminal_link_id' => $target->id]);

            return [$owner, $source->account->fresh(), $target->account->fresh(), $source, $target, null];
        }
        $connection = $kind === 'ctrader' ? CTraderConnection::factory()->create(['user_id' => $owner->id]) : null;
        $environment = $connection ? ['mode' => 'ctrader_demo', 'platform' => 'ctrader', 'account_type' => 'HEDGED', 'ctrader_connection_id' => $connection->id] : [];
        $master = TradingAccount::create([...$this->account('Master'), 'user_id' => $owner->id, ...$environment])->refresh();
        $follower = TradingAccount::create([...$this->account('Follower'), 'user_id' => $owner->id, ...$environment])->refresh();
        $source = $connection ? CTraderSymbol::factory()->create(['trading_account_id' => $master->id, 'lot_size' => 10000000, 'digits' => 5, 'base_currency' => 'EUR', 'quote_currency' => 'USD']) : null;
        $target = $connection ? CTraderSymbol::factory()->create(['trading_account_id' => $follower->id, 'lot_size' => 20000000, 'digits' => 5, 'base_currency' => 'EUR', 'quote_currency' => 'USD']) : null;

        return [$owner, $master, $follower, $source, $target, $connection];
    }

    private function account(string $name): array
    {
        return ['name' => $name, 'platform' => 'paper', 'broker' => 'Paper', 'login' => $name, 'max_order_micros' => 1000000, 'max_exposure_micros' => 5000000];
    }

    private function body(TradingAccount $master, TradingAccount $follower, array $changes = []): array
    {
        return ['master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'symbol' => 'EURUSD', 'master_volume_micros' => 123456,
            'multiplier_bps' => 15000, 'fixed_volume_micros' => null, ...$changes];
    }

    private function spec(string $name, array $changes = []): array
    {
        return ['name' => $name, 'min_lot_micros' => 10000, 'max_lot_micros' => 100000000, 'lot_step_micros' => 10000,
            'contract_size' => '100000', 'digits' => 5, 'base_currency' => 'EUR', 'quote_currency' => 'USD', ...$changes];
    }
}
