<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\CopyRule;
use App\Models\CopyRuleTemplate;
use App\Models\TradingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class RuleTemplateTest extends TestCase
{
    use RefreshDatabase;

    public function test_template_endpoints_require_an_authenticated_session(): void
    {
        $template = CopyRuleTemplate::factory()->create();
        $this->getJson('/api/v1/rule-templates')->assertUnauthorized();
        $this->postJson('/api/v1/rule-templates', $this->body())->assertUnauthorized();
        $this->deleteJson('/api/v1/rule-templates/'.$template->id)->assertUnauthorized();

        $this->assertDatabaseCount('copy_rule_templates', 1);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_creation_returns_only_the_complete_portable_configuration_and_audits_without_trading_side_effects(): void
    {
        $this->travelTo(now()->startOfSecond());
        $owner = User::factory()->create();
        Http::preventStrayRequests();
        Queue::fake();
        $response = $this->actingAs($owner)->postJson('/api/v1/rule-templates', $this->body(['name' => '  Mattina UTC  ', 'multiplier_bps' => '12500', 'fixed_volume_micros' => '123456']))
            ->assertCreated()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('replayed', false);

        $this->assertSame(['template', 'replayed'], array_keys($response->json()));
        $this->assertSame(['id', 'name', 'multiplier_bps', 'fixed_volume_micros', 'symbols', 'opening_policy', 'created_at'], array_keys($response->json('template')));
        $response->assertJsonPath('template.name', 'Mattina UTC')->assertJsonPath('template.multiplier_bps', 12500)
            ->assertJsonPath('template.fixed_volume_micros', 123456)->assertJsonPath('template.symbols', ['EURUSD', 'GBPUSD'])->assertJsonPath('template.opening_policy', null)
            ->assertJsonPath('template.created_at', now()->utc()->toISOString());
        $this->assertSame(hash('sha256', 'mattina utc'), CopyRuleTemplate::sole()->getRawOriginal('name_key'));
        $this->assertSame(['template_id' => $response->json('template.id')], AuditEntry::sole()->context);
        $this->assertSame('rule_template.created', AuditEntry::sole()->action);
        foreach (['trading_accounts', 'copy_rules', 'copy_executions', 'trade_events', 'billing_usages', 'billing_usage_periods'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_same_normalized_name_and_canonical_settings_replay_without_an_extra_audit(): void
    {
        $owner = User::factory()->create();
        $policy = ['windows' => [
            ['end_minute' => 900, 'start_minute' => 840, 'day' => 5],
            ['start_minute' => 480, 'day' => 1, 'end_minute' => 600],
        ], 'sides' => ['sell', 'buy']];
        $first = $this->actingAs($owner)->postJson('/api/v1/rule-templates', $this->body(['name' => '  Sessione ÉU  ', 'opening_policy' => $policy]))->assertCreated()->json('template');

        $replay = $this->postJson('/api/v1/rule-templates', $this->body(['name' => 'sessione éu', 'symbols' => ['EURUSD', 'GBPUSD'], 'opening_policy' => [
            'sides' => ['buy', 'sell'], 'windows' => [
                ['day' => 1, 'end_minute' => 600, 'start_minute' => 480],
                ['day' => 5, 'start_minute' => 840, 'end_minute' => 900],
            ],
        ]]))->assertOk()->assertJsonPath('replayed', true);

        $this->assertSame($first, $replay->json('template'));
        $this->assertSame(['day' => 1, 'start_minute' => 480, 'end_minute' => 600], $first['opening_policy']['windows'][0]);
        $this->assertDatabaseCount('copy_rule_templates', 1);
        $this->assertDatabaseCount('audit_entries', 1);
    }

    public function test_unrestricted_policy_is_canonical_null_and_replays_an_explicit_null_reset(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner)->postJson('/api/v1/rule-templates', $this->body(['opening_policy' => ['sides' => ['sell', 'buy'], 'windows' => null]]))
            ->assertCreated()->assertJsonPath('template.opening_policy', null)->assertJsonPath('template.fixed_volume_micros', null);
        $this->postJson('/api/v1/rule-templates', $this->body())->assertOk()->assertJsonPath('replayed', true);
        $this->assertDatabaseCount('audit_entries', 1);
    }

    #[DataProvider('changedSettings')]
    public function test_a_name_collision_with_changed_settings_returns_422_without_overwriting_the_saved_template(array $changes): void
    {
        $owner = User::factory()->create();
        $first = $this->actingAs($owner)->postJson('/api/v1/rule-templates', $this->body())->assertCreated()->json('template');
        $this->postJson('/api/v1/rule-templates', $this->body(['name' => ' sessione ', ...$changes]))
            ->assertUnprocessable()->assertJsonValidationErrors('name')->assertJsonPath('errors.name.0', 'Hai già un modello con questo nome e impostazioni diverse. Scegli un altro nome.');

        $this->assertSame($first, $this->getJson('/api/v1/rule-templates')->assertOk()->json('data.0'));
        $this->assertDatabaseCount('copy_rule_templates', 1);
        $this->assertDatabaseCount('audit_entries', 1);
    }

    public static function changedSettings(): array
    {
        return [[['multiplier_bps' => 20000]], [['fixed_volume_micros' => 100000]], [['symbols' => ['EURUSD']]], [['opening_policy' => ['sides' => ['sell'], 'windows' => null]]]];
    }

    public function test_listing_and_deletion_are_tenant_scoped_and_do_not_disclose_internal_keys(): void
    {
        $owner = User::factory()->create();
        $foreign = CopyRuleTemplate::factory()->create(['name' => 'Foreign private model']);
        $zeta = CopyRuleTemplate::factory()->create(['user_id' => $owner->id, 'name' => 'Zeta']);
        $alpha = CopyRuleTemplate::factory()->create(['user_id' => $owner->id, 'name' => 'Alpha']);
        $response = $this->actingAs($owner)->getJson('/api/v1/rule-templates')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('limit', 20)->assertJsonCount(2, 'data');

        $this->assertSame([$alpha->id, $zeta->id], array_column($response->json('data'), 'id'));
        foreach (['user_id', 'name_key', 'settings_hash', 'updated_at', 'Foreign private model'] as $private) {
            $response->assertDontSee($private);
        }
        $this->deleteJson('/api/v1/rule-templates/'.$foreign->id)->assertNotFound();
        $this->deleteJson('/api/v1/rule-templates/999999')->assertNotFound();
        $this->deleteJson('/api/v1/rule-templates/not-an-id')->assertNotFound();
        $this->assertDatabaseCount('copy_rule_templates', 3);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_each_tenant_can_use_the_same_normalized_name_independently(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $this->actingAs($owner)->postJson('/api/v1/rule-templates', $this->body())->assertCreated();
        $this->actingAs($other)->postJson('/api/v1/rule-templates', $this->body(['multiplier_bps' => 20000]))->assertCreated();

        $this->getJson('/api/v1/rule-templates')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.multiplier_bps', 20000);
        $this->assertDatabaseCount('copy_rule_templates', 2);
    }

    public function test_the_twentieth_template_is_allowed_replay_still_works_at_the_cap_and_deletion_frees_a_slot(): void
    {
        $owner = User::factory()->create();
        CopyRuleTemplate::factory()->count(19)->create(['user_id' => $owner->id]);
        $created = $this->actingAs($owner)->postJson('/api/v1/rule-templates', $this->body())->assertCreated()->json('template.id');
        $this->postJson('/api/v1/rule-templates', $this->body())->assertOk()->assertJsonPath('replayed', true);
        $this->postJson('/api/v1/rule-templates', $this->body(['name' => 'Beyond the cap']))->assertUnprocessable()->assertJsonValidationErrors('templates');
        $this->postJson('/api/v1/rule-templates', $this->body(['multiplier_bps' => 20000]))->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertDatabaseCount('copy_rule_templates', 20);
        $this->assertDatabaseCount('audit_entries', 1);

        $this->deleteJson('/api/v1/rule-templates/'.$created)->assertNoContent()->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson('/api/v1/rule-templates', $this->body(['name' => 'Replacement']))->assertCreated();
        $this->assertDatabaseCount('copy_rule_templates', 20);
        $this->assertSame(['rule_template.created', 'rule_template.deleted', 'rule_template.created'], AuditEntry::orderBy('id')->pluck('action')->all());
    }

    public function test_template_mutations_preserve_accounts_rules_and_the_existing_configuration_version(): void
    {
        $owner = User::factory()->create();
        $master = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Master', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'master']);
        $follower = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Follower', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'follower']);
        $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'multiplier_bps' => 10000, 'symbols' => ['EURUSD']]);
        $rule->forceFill(['config_version' => 7])->save();
        $before = $rule->fresh()->getRawOriginal();
        $created = $this->actingAs($owner)->postJson('/api/v1/rule-templates', $this->body(['fixed_volume_micros' => 500000]))->assertCreated()->json('template.id');
        $this->deleteJson('/api/v1/rule-templates/'.$created)->assertNoContent();

        $this->assertSame($before, $rule->fresh()->getRawOriginal());
        $this->assertSame(0, $master->fresh()->config_version);
        $this->assertSame(0, $follower->fresh()->config_version);
        $this->assertDatabaseCount('copy_executions', 0);
        $this->assertSame(['template_id' => $created], AuditEntry::where('action', 'rule_template.deleted')->sole()->context);
    }

    public function test_full_settings_are_required_including_explicit_nullable_resets(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner)->postJson('/api/v1/rule-templates', [])->assertUnprocessable()->assertJsonValidationErrors(['name', 'multiplier_bps', 'fixed_volume_micros', 'symbols', 'opening_policy']);
        $this->postJson('/api/v1/rule-templates', ['name' => 'Incomplete', 'multiplier_bps' => 10000, 'symbols' => ['EURUSD']])
            ->assertUnprocessable()->assertJsonValidationErrors(['fixed_volume_micros', 'opening_policy']);
        $this->assertDatabaseCount('copy_rule_templates', 0);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    #[DataProvider('invalidSettings')]
    public function test_invalid_template_settings_return_422_without_persisting_a_template(string $field, mixed $value, string $error): void
    {
        $this->actingAs(User::factory()->create())->postJson('/api/v1/rule-templates', $this->body([$field => $value]), [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->assertDatabaseCount('copy_rule_templates', 0);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public static function invalidSettings(): array
    {
        return [
            ['name', '   ', 'name'], ['name', str_repeat('a', 81), 'name'], ['name', null, 'name'],
            ['multiplier_bps', 0, 'multiplier_bps'], ['multiplier_bps', 100001, 'multiplier_bps'], ['multiplier_bps', true, 'multiplier_bps'], ['multiplier_bps', 1.0, 'multiplier_bps'],
            ['fixed_volume_micros', 0, 'fixed_volume_micros'], ['fixed_volume_micros', 100000001, 'fixed_volume_micros'], ['fixed_volume_micros', true, 'fixed_volume_micros'], ['fixed_volume_micros', 1.0, 'fixed_volume_micros'],
            ['symbols', [], 'symbols'], ['symbols', ['EURUSD', 'EURUSD'], 'symbols.0'], ['symbols', ['XAUUSD|buy'], 'symbols.0'], ['symbols', ['chosen' => 'EURUSD'], 'symbols'],
            ['opening_policy', ['sides' => ['buy'], 'windows' => []], 'opening_policy'],
            ['opening_policy', ['sides' => [], 'windows' => null], 'opening_policy'],
            ['opening_policy', ['sides' => ['buy', 'buy'], 'windows' => null], 'opening_policy'],
            ['opening_policy', ['sides' => ['buy'], 'windows' => [['day' => 1, 'start_minute' => 600, 'end_minute' => 600]]], 'opening_policy'],
            ['opening_policy', ['sides' => ['buy'], 'windows' => [['day' => 1, 'start_minute' => 480, 'end_minute' => 600], ['day' => 1, 'start_minute' => 540, 'end_minute' => 700]]], 'opening_policy'],
            ['opening_policy', ['sides' => ['buy'], 'windows' => [['day' => 1, 'start_minute' => 0.0, 'end_minute' => 1440]]], 'opening_policy'],
        ];
    }

    #[DataProvider('forbiddenFields')]
    public function test_nonportable_and_unknown_fields_are_rejected_instead_of_stored(string $field): void
    {
        $this->actingAs(User::factory()->create())->postJson('/api/v1/rule-templates', $this->body([$field => 'PRIVATE_INPUT']))
            ->assertUnprocessable()->assertJsonValidationErrors('template')->assertDontSee('PRIVATE_INPUT');
        $this->assertDatabaseCount('copy_rule_templates', 0);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public static function forbiddenFields(): array
    {
        return array_map(fn (string $field): array => [$field], ['user_id', 'master_account_id', 'follower_account_id', 'symbol_mappings', 'enabled', 'config_version', 'expected_version', 'token', 'name_key', 'settings_hash', 'unknown']);
    }

    public function test_nested_extra_policy_fields_are_rejected(): void
    {
        $this->actingAs(User::factory()->create())->postJson('/api/v1/rule-templates', $this->body(['opening_policy' => ['sides' => ['buy'], 'windows' => null, 'token' => 'PRIVATE_INPUT']]))
            ->assertUnprocessable()->assertJsonValidationErrors('opening_policy')->assertDontSee('PRIVATE_INPUT');
        $this->assertDatabaseCount('copy_rule_templates', 0);
    }

    public function test_session_revocation_prevents_listing_creating_or_deleting_templates(): void
    {
        $template = CopyRuleTemplate::factory()->create();
        $owner = User::findOrFail($template->user_id);
        $owner->forceFill(['auth_version' => 1])->save();
        $this->actingAs($owner)->withSession(['auth.version' => 0])->getJson('/api/v1/rule-templates')->assertUnauthorized();
        $this->actingAs($owner)->withSession(['auth.version' => 0])->postJson('/api/v1/rule-templates', $this->body())->assertUnauthorized();
        $this->actingAs($owner)->withSession(['auth.version' => 0])->deleteJson('/api/v1/rule-templates/'.$template->id)->assertUnauthorized();
        $this->assertDatabaseCount('copy_rule_templates', 1);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_mutations_require_csrf_tokens(): void
    {
        $template = CopyRuleTemplate::factory()->create();
        $environment = $this->app->environment();
        $this->app->detectEnvironment(fn (): string => 'local');
        try {
            $this->actingAs(User::findOrFail($template->user_id))->postJson('/api/v1/rule-templates', $this->body())->assertStatus(419);
            $this->deleteJson('/api/v1/rule-templates/'.$template->id)->assertStatus(419);
        } finally {
            $this->app->detectEnvironment(fn (): string => $environment);
        }
        $this->assertDatabaseCount('copy_rule_templates', 1);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    #[DataProvider('auditOperations')]
    public function test_audit_failure_rolls_back_template_creation_and_deletion(string $operation): void
    {
        $template = CopyRuleTemplate::factory()->create();
        Exceptions::fake([RuntimeException::class]);
        Event::listen('eloquent.creating: '.AuditEntry::class, function (): never {
            throw new RuntimeException('Template audit unavailable');
        });
        $this->actingAs(User::findOrFail($template->user_id));
        if ($operation === 'create') {
            $this->postJson('/api/v1/rule-templates', $this->body())->assertStatus(500);
        } else {
            $this->deleteJson('/api/v1/rule-templates/'.$template->id)->assertStatus(500);
        }

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Template audit unavailable');
        $this->assertDatabaseCount('copy_rule_templates', 1);
        $this->assertDatabaseHas('copy_rule_templates', ['id' => $template->id]);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public static function auditOperations(): array
    {
        return [['create'], ['delete']];
    }

    public function test_creation_rate_limit_counts_replays_and_is_scoped_to_the_owner(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner)->postJson('/api/v1/rule-templates', $this->body())->assertCreated();
        for ($attempt = 1; $attempt < 30; $attempt++) {
            $this->postJson('/api/v1/rule-templates', $this->body())->assertOk()->assertJsonPath('replayed', true);
        }
        $this->postJson('/api/v1/rule-templates', $this->body())->assertTooManyRequests()->assertHeader('Retry-After');
        $this->actingAs(User::factory()->create())->postJson('/api/v1/rule-templates', $this->body())->assertCreated();
        $this->assertDatabaseCount('copy_rule_templates', 2);
        $this->assertDatabaseCount('audit_entries', 2);
    }

    public function test_migration_refuses_to_remove_saved_templates(): void
    {
        CopyRuleTemplate::factory()->create();
        $migration = require database_path('migrations/2026_12_06_192044_create_copy_rule_templates_table.php');
        try {
            $migration->down();
            $this->fail('Saved templates must remain available.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('saved configurations', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('copy_rule_templates'));
        $this->assertDatabaseCount('copy_rule_templates', 1);
    }

    public function test_replay_is_stable_when_the_stored_json_object_members_are_reordered(): void
    {
        $owner = User::factory()->create();
        $body = $this->body(['opening_policy' => ['sides' => ['sell'], 'windows' => [['day' => 1, 'start_minute' => 480, 'end_minute' => 600]]]]);
        $id = $this->actingAs($owner)->postJson('/api/v1/rule-templates', $body)->assertCreated()->json('template.id');
        DB::table('copy_rule_templates')->where('id', $id)->update(['opening_policy' => json_encode(['windows' => [['end_minute' => 600, 'day' => 1, 'start_minute' => 480]], 'sides' => ['sell']])]);

        $this->postJson('/api/v1/rule-templates', $body)->assertOk()->assertJsonPath('replayed', true)
            ->assertJsonPath('template.opening_policy.windows.0', ['day' => 1, 'start_minute' => 480, 'end_minute' => 600]);
        $this->assertDatabaseCount('audit_entries', 1);
    }

    /** @param array<string, mixed> $changes */
    private function body(array $changes = []): array
    {
        return ['name' => 'Sessione', 'multiplier_bps' => 10000, 'fixed_volume_micros' => null, 'symbols' => ['GBPUSD', 'EURUSD'], 'opening_policy' => null, ...$changes];
    }
}
