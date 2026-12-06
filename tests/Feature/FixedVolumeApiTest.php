<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\CopyRule;
use App\Models\TradingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FixedVolumeApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_fixed_volume_is_persisted_as_integer_micro_lots_and_visible_in_the_owned_overview_and_audit(): void
    {
        [$owner, $master, $follower] = $this->scenario();

        $response = $this->actingAs($owner)->postJson('/api/v1/rules', [...$this->body($master, $follower), 'fixed_volume_micros' => '250000'])
            ->assertCreated()->assertJsonPath('fixed_volume_micros', 250000);

        $this->assertSame(250000, CopyRule::findOrFail($response->json('id'))->fixed_volume_micros);
        $this->getJson('/api/v1/overview')->assertOk()->assertJsonPath('rules.0.fixed_volume_micros', 250000);
        $this->assertSame(250000, AuditEntry::where('action', 'rule.created')->sole()->context['fixed_volume_micros']);
    }

    public function test_legacy_requests_use_multiplier_and_updates_preserve_fixed_volume_until_explicitly_reset(): void
    {
        [$owner, $master, $follower] = $this->scenario();
        $id = $this->actingAs($owner)->postJson('/api/v1/rules', $this->body($master, $follower))
            ->assertCreated()->assertJsonPath('fixed_volume_micros', null)->json('id');
        $this->patchJson('/api/v1/rules/'.$id, ['fixed_volume_micros' => 100000000])->assertOk()->assertJsonPath('fixed_volume_micros', 100000000);
        $this->patchJson('/api/v1/rules/'.$id, ['enabled' => false, 'multiplier_bps' => 5000])
            ->assertOk()->assertJsonPath('fixed_volume_micros', 100000000)->assertJsonPath('multiplier_bps', 5000);

        $this->patchJson('/api/v1/rules/'.$id, ['fixed_volume_micros' => null])->assertOk()->assertJsonPath('fixed_volume_micros', null);

        $this->assertDatabaseHas('copy_rules', ['id' => $id, 'fixed_volume_micros' => null, 'multiplier_bps' => 5000]);
        $this->assertSame(['fixed_volume_micros' => null], AuditEntry::where('action', 'rule.updated')->orderByDesc('id')->firstOrFail()->context['changes']);
    }

    public function test_a_single_micro_lot_is_valid_configuration_and_is_not_silently_rounded_up_by_the_api(): void
    {
        [$owner, $master, $follower] = $this->scenario();

        $response = $this->actingAs($owner)->postJson('/api/v1/rules', [...$this->body($master, $follower), 'fixed_volume_micros' => 1])
            ->assertCreated()->assertJsonPath('fixed_volume_micros', 1);

        $this->assertSame(1, CopyRule::findOrFail($response->json('id'))->fixed_volume_micros);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    #[DataProvider('invalidVolumes')]
    public function test_invalid_fixed_volume_returns_422_without_creating_or_modifying_a_rule(mixed $volume): void
    {
        [$owner, $master, $follower] = $this->scenario();
        $this->actingAs($owner)->postJson('/api/v1/rules', [...$this->body($master, $follower), 'fixed_volume_micros' => $volume], [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable()->assertJsonValidationErrors('fixed_volume_micros');
        $this->assertDatabaseCount('copy_rules', 0);
        $rule = CopyRule::create([...$this->body($master, $follower), 'user_id' => $owner->id]);

        $this->patchJson('/api/v1/rules/'.$rule->id, ['fixed_volume_micros' => $volume], [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable()->assertJsonValidationErrors('fixed_volume_micros');

        $this->assertNull($rule->fresh()->fixed_volume_micros);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public static function invalidVolumes(): array
    {
        return ['zero' => [0], 'negative' => [-1], 'above limit' => [100000001], 'fraction' => [0.25], 'float integer' => [1.0],
            'overflow string' => ['999999999999999999999999999999999999999'], 'array' => [[100000]], 'boolean' => [true]];
    }

    public function test_mutations_require_authentication_current_session_and_owned_accounts(): void
    {
        [$owner, $master, $follower] = $this->scenario();
        $rule = CopyRule::create([...$this->body($master, $follower), 'user_id' => $owner->id]);
        $this->postJson('/api/v1/rules', [...$this->body($master, $follower), 'fixed_volume_micros' => 100000])->assertUnauthorized();
        $this->patchJson('/api/v1/rules/'.$rule->id, ['fixed_volume_micros' => 100000])->assertUnauthorized();
        $other = User::factory()->create();
        $this->actingAs($other)->postJson('/api/v1/rules', [...$this->body($master, $follower), 'fixed_volume_micros' => 100000])->assertNotFound();
        $this->patchJson('/api/v1/rules/'.$rule->id, ['fixed_volume_micros' => 100000, 'user_id' => $other->id])->assertNotFound();
        $this->actingAs($owner)->withSession(['auth.version' => 0]);
        $owner->forceFill(['auth_version' => 1])->save();

        $this->actingAs($owner->fresh())->patchJson('/api/v1/rules/'.$rule->id, ['fixed_volume_micros' => 100000])->assertUnauthorized();

        $this->assertNull($rule->fresh()->fixed_volume_micros);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_fixed_volume_mutations_require_csrf_outside_the_test_bypass(): void
    {
        [$owner, $master, $follower] = $this->scenario();
        $rule = CopyRule::create([...$this->body($master, $follower), 'user_id' => $owner->id]);
        $environment = $this->app->environment();
        $this->app->detectEnvironment(fn (): string => 'local');
        try {
            $this->actingAs($owner)->patchJson('/api/v1/rules/'.$rule->id, ['fixed_volume_micros' => 100000])->assertStatus(419);
        } finally {
            $this->app->detectEnvironment(fn (): string => $environment);
        }

        $this->assertNull($rule->fresh()->fixed_volume_micros);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    /** @return array{User, TradingAccount, TradingAccount} */
    private function scenario(): array
    {
        $owner = User::factory()->create();
        $accounts = [];
        foreach (['master', 'follower'] as $name) {
            $accounts[] = TradingAccount::create(['user_id' => $owner->id, 'name' => $name, 'platform' => 'paper', 'broker' => 'Paper', 'login' => $name])->refresh();
        }

        return [$owner, $accounts[0], $accounts[1]];
    }

    private function body(TradingAccount $master, TradingAccount $follower): array
    {
        return ['master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'multiplier_bps' => 10000, 'symbols' => ['EURUSD']];
    }
}
