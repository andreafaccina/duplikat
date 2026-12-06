<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\CopyRule;
use App\Models\TradingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OpeningPolicyApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_canonicalizes_the_policy_and_returns_it_in_the_owned_overview_and_audit(): void
    {
        [$owner, $master, $follower] = $this->scenario();
        $policy = ['sides' => ['sell', 'buy'], 'windows' => [
            ['day' => 7, 'start_minute' => 0, 'end_minute' => 1440],
            ['day' => 1, 'start_minute' => 600, 'end_minute' => 660],
            ['day' => 1, 'start_minute' => 540, 'end_minute' => 600],
        ]];
        $expected = ['sides' => ['buy', 'sell'], 'windows' => [$policy['windows'][2], $policy['windows'][1], $policy['windows'][0]]];

        $response = $this->actingAs($owner)->postJson('/api/v1/rules', [...$this->body($master, $follower), 'opening_policy' => $policy])->assertCreated();

        $response->assertJsonPath('opening_policy', $expected);
        $this->assertSameJsonObject($expected, CopyRule::findOrFail($response->json('id'))->opening_policy);
        $overview = $this->getJson('/api/v1/overview')->assertOk();
        $this->assertSameJsonObject($expected, $overview->json('rules.0.opening_policy'));
        $this->assertSameJsonObject($expected, AuditEntry::where('action', 'rule.created')->sole()->context['opening_policy']);
    }

    public function test_omitting_the_policy_preserves_it_and_explicit_null_removes_it_with_an_audit(): void
    {
        [$owner, $master, $follower] = $this->scenario();
        $policy = ['sides' => ['sell'], 'windows' => null];
        $rule = CopyRule::create([...$this->body($master, $follower), 'user_id' => $owner->id, 'opening_policy' => $policy]);

        $this->actingAs($owner)->patchJson('/api/v1/rules/'.$rule->id, ['enabled' => false])
            ->assertOk()->assertJsonPath('opening_policy', $policy);
        $this->assertSame($policy, $rule->fresh()->opening_policy);
        $this->patchJson('/api/v1/rules/'.$rule->id, ['opening_policy' => null])->assertOk()->assertJsonPath('opening_policy', null);

        $this->assertNull($rule->fresh()->opening_policy);
        $this->assertSame(['opening_policy' => null], AuditEntry::where('action', 'rule.updated')->orderByDesc('id')->firstOrFail()->context['changes']);
    }

    public function test_legacy_requests_stay_unrestricted_and_both_sides_without_windows_normalize_to_null(): void
    {
        [$owner, $master, $follower] = $this->scenario();
        $response = $this->actingAs($owner)->postJson('/api/v1/rules', $this->body($master, $follower))
            ->assertCreated()->assertJsonPath('opening_policy', null);
        $id = $response->json('id');
        $this->patchJson('/api/v1/rules/'.$id, ['opening_policy' => ['sides' => ['buy'], 'windows' => null]])
            ->assertOk()->assertJsonPath('opening_policy.sides', ['buy']);

        $this->patchJson('/api/v1/rules/'.$id, ['opening_policy' => ['sides' => ['sell', 'buy'], 'windows' => null]])
            ->assertOk()->assertJsonPath('opening_policy', null);

        $this->assertDatabaseHas('copy_rules', ['id' => $id, 'opening_policy' => null]);
    }

    #[DataProvider('invalidPolicies')]
    public function test_invalid_policies_return_422_without_creating_or_modifying_a_rule(mixed $policy): void
    {
        [$owner, $master, $follower] = $this->scenario();
        $this->actingAs($owner)->postJson('/api/v1/rules', [...$this->body($master, $follower), 'opening_policy' => $policy])
            ->assertUnprocessable()->assertJsonValidationErrors('opening_policy')
            ->assertJsonPath('errors.opening_policy.0', 'Specifica direzioni buy/sell e fino a 28 fasce UTC valide, senza sovrapposizioni nello stesso giorno.');
        $this->assertDatabaseCount('copy_rules', 0);
        $rule = CopyRule::create([...$this->body($master, $follower), 'user_id' => $owner->id]);

        $this->patchJson('/api/v1/rules/'.$rule->id, ['opening_policy' => $policy])
            ->assertUnprocessable()->assertJsonValidationErrors('opening_policy');

        $this->assertNull($rule->fresh()->opening_policy);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public static function invalidPolicies(): array
    {
        return [
            'scalar rather than policy' => ['buy'],
            'unknown nested property' => [['sides' => ['buy'], 'windows' => [['day' => 1, 'start_minute' => 0, 'end_minute' => 1440, 'user_id' => 1]]]],
            'empty object or list' => [[]],
        ];
    }

    public function test_authentication_and_tenant_ownership_protect_policy_mutations(): void
    {
        [$owner, $master, $follower] = $this->scenario();
        $rule = CopyRule::create([...$this->body($master, $follower), 'user_id' => $owner->id]);
        $policy = ['sides' => ['buy'], 'windows' => null];
        $this->postJson('/api/v1/rules', [...$this->body($master, $follower), 'opening_policy' => $policy])->assertUnauthorized();
        $this->patchJson('/api/v1/rules/'.$rule->id, ['opening_policy' => $policy])->assertUnauthorized();
        $other = User::factory()->create();

        $this->actingAs($other)->postJson('/api/v1/rules', [...$this->body($master, $follower), 'opening_policy' => $policy])->assertNotFound();
        $this->patchJson('/api/v1/rules/'.$rule->id, ['opening_policy' => $policy, 'user_id' => $other->id])->assertNotFound();

        $this->getJson('/api/v1/overview')->assertOk()->assertJsonCount(0, 'rules');
        $this->assertNull($rule->fresh()->opening_policy);
        $this->assertDatabaseCount('copy_rules', 1);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_policy_mutations_require_csrf_outside_the_test_bypass(): void
    {
        [$owner, $master, $follower] = $this->scenario();
        $rule = CopyRule::create([...$this->body($master, $follower), 'user_id' => $owner->id]);
        $environment = $this->app->environment();
        $this->app->detectEnvironment(fn (): string => 'local');
        try {
            $this->actingAs($owner)->patchJson('/api/v1/rules/'.$rule->id, ['opening_policy' => ['sides' => ['buy'], 'windows' => null]])->assertStatus(419);
        } finally {
            $this->app->detectEnvironment(fn (): string => $environment);
        }

        $this->assertNull($rule->fresh()->opening_policy);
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
