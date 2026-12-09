<?php

namespace Tests\Feature;

use App\Models\CopyRule;
use App\Models\TradingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RiskSettingsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_rollback_cannot_silently_remove_configured_monetary_limits(): void
    {
        [, , $follower] = $this->scenario();
        $follower->update(['risk_limits' => ['currency' => 'EUR', 'max_floating_loss' => '50']]);
        $migration = require database_path('migrations/2026_12_08_193445_add_economic_risk_to_trading_accounts_and_copy_rules.php');
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_opt_in_policy_persists_without_fabricating_economics_and_patch_preserves_until_explicit_null(): void
    {
        [$owner, $master, $follower] = $this->scenario();
        $id = $this->actingAs($owner)->postJson('/api/v1/rules', [...$this->body($master, $follower),
            'risk_policy' => ['mode' => 'risk_percent', 'risk_bps' => 100]])->assertCreated()
            ->assertJsonPath('risk_policy', ['mode' => 'risk_percent', 'risk_bps' => 100])->json('id');
        $this->patchJson('/api/v1/rules/'.$id, ['enabled' => false])->assertOk()->assertJsonPath('risk_policy.risk_bps', 100);
        $this->patchJson('/api/v1/rules/'.$id, ['risk_policy' => null, 'fixed_volume_micros' => 250000])->assertOk()
            ->assertJsonPath('risk_policy', null)->assertJsonPath('fixed_volume_micros', 250000);

        $this->assertNull($follower->fresh()->economic_snapshot);
        $this->assertNull(CopyRule::findOrFail($id)->risk_policy);
    }

    public function test_fixed_and_economic_sizing_are_mutually_exclusive_using_the_effective_locked_configuration(): void
    {
        [$owner, $master, $follower] = $this->scenario();
        $this->actingAs($owner)->postJson('/api/v1/rules', [...$this->body($master, $follower),
            'risk_policy' => ['mode' => 'equity_proportional'], 'fixed_volume_micros' => 100000])
            ->assertUnprocessable()->assertJsonValidationErrors('risk_policy');
        $rule = CopyRule::create([...$this->body($master, $follower), 'user_id' => $owner->id, 'fixed_volume_micros' => 100000]);
        $this->patchJson('/api/v1/rules/'.$rule->id, ['risk_policy' => ['mode' => 'equity_proportional']])
            ->assertUnprocessable()->assertJsonValidationErrors('risk_policy');
        $this->patchJson('/api/v1/rules/'.$rule->id, ['risk_policy' => ['mode' => 'equity_proportional'], 'fixed_volume_micros' => null])
            ->assertOk()->assertJsonPath('risk_policy.mode', 'equity_proportional');
        $this->patchJson('/api/v1/rules/'.$rule->id, ['fixed_volume_micros' => 100000])
            ->assertUnprocessable()->assertJsonValidationErrors('risk_policy');
    }

    public function test_owned_account_limits_are_decimal_strings_versioned_and_never_accept_manual_broker_snapshots(): void
    {
        [$owner, $master, $follower] = $this->scenario();
        $this->actingAs($owner)->patchJson('/api/v1/accounts/'.$follower->id,
            ['risk_limits' => ['currency' => 'EUR', 'min_free_margin' => '000123.45000000', 'max_floating_loss' => '100.00'], 'expected_version' => 0])
            ->assertOk()->assertJsonPath('risk_limits', ['currency' => 'EUR', 'min_free_margin' => '123.45', 'max_floating_loss' => '100'])
            ->assertJsonPath('config_version', 1);
        $this->patchJson('/api/v1/accounts/'.$follower->id, ['status' => 'paused'])->assertOk()->assertJsonPath('risk_limits.max_floating_loss', '100');
        $this->patchJson('/api/v1/accounts/'.$follower->id, ['risk_limits' => null, 'expected_version' => 0])->assertConflict();
        $this->patchJson('/api/v1/accounts/'.$follower->id, ['economic_snapshot' => ['equity' => '100000']])
            ->assertUnprocessable()->assertJsonValidationErrors('economic_snapshot');
        $this->patchJson('/api/v1/accounts/'.$follower->id, ['risk_limits' => ['currency' => 'USD', 'max_trade_risk' => '1']])
            ->assertUnprocessable()->assertJsonValidationErrors('risk_limits');
        $this->patchJson('/api/v1/accounts/'.$follower->id, ['risk_limits' => null])->assertOk()->assertJsonPath('risk_limits', null);
        $this->assertNull($follower->fresh()->economic_snapshot);
    }

    #[DataProvider('invalidSettings')]
    public function test_invalid_shapes_units_and_precision_do_not_modify_the_configuration(string $field, mixed $value): void
    {
        [$owner, $master, $follower] = $this->scenario();
        $rule = CopyRule::create([...$this->body($master, $follower), 'user_id' => $owner->id]);
        $path = $field === 'risk_policy' ? '/api/v1/rules/'.$rule->id : '/api/v1/accounts/'.$follower->id;

        $this->actingAs($owner)->patchJson($path, [$field => $value], [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertSame(0, $rule->fresh()->config_version);
        $this->assertSame(0, $follower->fresh()->config_version);
    }

    public static function invalidSettings(): array
    {
        return ['unknown policy' => ['risk_policy', ['mode' => 'balance']], 'extra field' => ['risk_policy', ['mode' => 'equity_proportional', 'risk_bps' => 100]],
            'zero risk' => ['risk_policy', ['mode' => 'risk_percent', 'risk_bps' => 0]], 'float risk' => ['risk_policy', ['mode' => 'risk_percent', 'risk_bps' => 100.0]],
            'empty limits' => ['risk_limits', ['currency' => 'EUR']], 'float amount' => ['risk_limits', ['currency' => 'EUR', 'max_trade_risk' => 10.0]],
            'boolean amount' => ['risk_limits', ['currency' => 'EUR', 'max_trade_risk' => true]], 'too precise' => ['risk_limits', ['currency' => 'EUR', 'max_trade_risk' => '1.000000001']],
            'too large' => ['risk_limits', ['currency' => 'EUR', 'max_trade_risk' => '100000000000000']], 'zero loss' => ['risk_limits', ['currency' => 'EUR', 'max_floating_loss' => '0']],
            'unknown threshold' => ['risk_limits', ['currency' => 'EUR', 'daily_loss' => '1']]];
    }

    public function test_authentication_and_tenant_ownership_protect_economic_settings(): void
    {
        [$owner, $master, $follower] = $this->scenario();
        $rule = CopyRule::create([...$this->body($master, $follower), 'user_id' => $owner->id]);
        $this->patchJson('/api/v1/rules/'.$rule->id, ['risk_policy' => null])->assertUnauthorized();
        $this->actingAs(User::factory()->create())->patchJson('/api/v1/rules/'.$rule->id, ['risk_policy' => ['mode' => 'equity_proportional']])->assertNotFound();
        $this->patchJson('/api/v1/accounts/'.$follower->id, ['risk_limits' => ['currency' => 'EUR', 'min_free_margin' => '0']])->assertNotFound();
    }

    private function scenario(): array
    {
        $owner = User::factory()->create();
        $accounts = [];
        foreach (['master', 'follower'] as $name) {
            $accounts[] = TradingAccount::create(['user_id' => $owner->id, 'name' => $name, 'platform' => 'paper', 'broker' => 'Paper', 'login' => $name])->refresh();
        }

        return [$owner, ...$accounts];
    }

    private function body(TradingAccount $master, TradingAccount $follower): array
    {
        return ['master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'multiplier_bps' => 10000, 'symbols' => ['EURUSD']];
    }
}
