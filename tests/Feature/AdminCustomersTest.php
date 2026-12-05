<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\BillingPlan;
use App\Models\BillingSubscription;
use App\Models\BillingUsagePeriod;
use App\Models\CTraderConnection;
use App\Models\TerminalLink;
use App\Models\User;
use App\Services\AdminCustomers;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AdminCustomersTest extends TestCase
{
    use RefreshDatabase;

    private function administrator(): User
    {
        $administrator = User::factory()->create(['is_admin' => true]);
        $this->actingAs($administrator);

        return $administrator;
    }

    public function test_customer_management_requires_authentication_and_the_admin_role_before_finding_targets(): void
    {
        $this->getJson('/api/v1/admin/customers')->assertUnauthorized();
        $this->actingAs(User::factory()->create());

        $this->getJson('/api/v1/admin/customers')->assertForbidden();
        $this->getJson('/api/v1/admin/customers/999999')->assertForbidden();
        $this->patchJson('/api/v1/admin/customers/999999/copy-pause', ['paused' => true, 'expected_version' => 0, 'reason' => 'Verifica operativa'])->assertForbidden();
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_list_uses_a_stable_cursor_and_explicit_public_fields_without_secrets_or_n_plus_one_counts(): void
    {
        $this->freezeTime();
        $administrator = $this->administrator();
        User::factory()->count(52)->create();
        $customer = User::factory()->create(['name' => '<img src=x>', 'remember_token' => 'PRIVATE_REMEMBER', 'stripe_customer_id' => 'PRIVATE_CUSTOMER',
            'two_factor_secret' => 'PRIVATE_MFA', 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => ['PRIVATE_BACKUP'], 'auth_version' => 9]);
        TerminalLink::factory()->create(['user_id' => $customer->id]);
        DB::flushQueryLog();
        DB::enableQueryLog();

        $first = $this->getJson('/api/v1/admin/customers')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(50, 'data');

        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertSame(['id', 'name', 'email', 'email_verified', 'is_admin', 'mfa_enabled', 'copy_paused', 'admin_copy_paused', 'admin_copy_pause_version', 'created_at', 'counts'], array_keys($first->json('data.0')));
        $first->assertJsonPath('data.0.id', $customer->id)->assertJsonPath('data.0.name', '<img src=x>')->assertJsonPath('data.0.mfa_enabled', true)
            ->assertJsonPath('data.0.counts.accounts', 1)->assertJsonPath('data.0.counts.rules_enabled', 0);
        $this->assertLessThanOrEqual(10, count($queries));
        foreach (['PRIVATE_REMEMBER', 'PRIVATE_CUSTOMER', 'PRIVATE_MFA', 'PRIVATE_BACKUP', 'password', 'auth_version', 'two_factor_secret', 'token_hash'] as $private) {
            $this->assertStringNotContainsString($private, $first->getContent());
        }
        $second = $this->getJson('/api/v1/admin/customers?cursor='.urlencode($first->json('next_cursor')))->assertOk()->assertJsonCount(4, 'data');
        $this->assertSame([], array_intersect(array_column($first->json('data'), 'id'), array_column($second->json('data'), 'id')));
        $this->assertNull($second->json('next_cursor'));
        $this->assertSame($administrator->id, $second->json('data.3.id'));
    }

    public function test_search_treats_wildcards_as_literals_and_matches_name_or_normalized_email_prefixes(): void
    {
        $this->administrator();
        $literal = User::factory()->create(['name' => 'Literal_%! customer', 'email' => 'special_customer@example.test']);
        User::factory()->create(['name' => 'Literal_XX customer']);

        $this->getJson('/api/v1/admin/customers?'.http_build_query(['q' => 'Literal_%!']))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $literal->id);
        $this->getJson('/api/v1/admin/customers?'.http_build_query(['q' => 'SPECIAL_']))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $literal->id);
    }

    public function test_detail_exposes_effective_plan_quota_and_counts_without_provider_credentials_or_session_payload(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05T10:00:00Z'));
        Http::fake();
        $this->administrator();
        $customer = User::factory()->create(['stripe_customer_id' => 'PRIVATE_CUSTOMER']);
        $link = TerminalLink::factory()->create(['user_id' => $customer->id, 'token_hash' => hash('sha256', 'PRIVATE_TOKEN')]);
        TerminalLink::factory()->create(['user_id' => $customer->id, 'status' => 'revoked']);
        CTraderConnection::factory()->create(['user_id' => $customer->id, 'access_token' => 'PRIVATE_ACCESS', 'refresh_token' => 'PRIVATE_REFRESH']);
        $plan = BillingPlan::factory()->create(['max_copy_pairs' => 4, 'monthly_trade_limit' => 90]);
        BillingSubscription::factory()->create(['user_id' => $customer->id, 'billing_plan_id' => $plan->id]);
        BillingUsagePeriod::factory()->create(['user_id' => $customer->id, 'consumed_count' => 50, 'reserved_count' => 3]);

        $response = $this->getJson('/api/v1/admin/customers/'.$customer->id)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $response->assertJsonPath('customer.id', $customer->id)->assertJsonPath('counts.accounts', 2)->assertJsonPath('counts.terminal_links', 1)
            ->assertJsonPath('counts.ctrader_connections', 1)->assertJsonPath('plan.max_copy_pairs', 4)
            ->assertJsonPath('quota.monthly_trade_limit', 90)->assertJsonPath('quota.used', 50)->assertJsonPath('quota.reserved', 3)->assertJsonPath('renewal.state', 'ok');
        $this->assertSame(['code', 'name', 'max_copy_pairs'], array_keys($response->json('plan')));
        foreach (['PRIVATE_CUSTOMER', 'PRIVATE_ACCESS', 'PRIVATE_REFRESH', 'stripe_price_id', 'login', 'password', 'token_hash', 'session_id', 'user_agent', 'ip_address', 'payload'] as $private) {
            $this->assertStringNotContainsString($private, $response->getContent());
        }
        $this->getJson('/api/v1/admin/customers/999999')->assertNotFound();
        $this->assertDatabaseCount('audit_entries', 0);
        Http::assertNothingSent();
    }

    public function test_administrative_pause_is_versioned_audited_and_independent_from_the_user_pause(): void
    {
        $this->freezeTime();
        $administrator = $this->administrator();
        $customer = User::factory()->create(['copy_paused' => true]);
        $pause = ['paused' => true, 'expected_version' => 0, 'reason' => 'Verifica del collegamento'];

        $this->patchJson('/api/v1/admin/customers/'.$customer->id.'/copy-pause', $pause)->assertOk()
            ->assertJsonPath('changed', true)->assertJsonPath('replayed', false)->assertJsonPath('customer.admin_copy_pause_version', 1);
        $this->patchJson('/api/v1/admin/customers/'.$customer->id.'/copy-pause', $pause)->assertOk()
            ->assertJsonPath('changed', false)->assertJsonPath('replayed', true);
        $this->patchJson('/api/v1/admin/customers/'.$customer->id.'/copy-pause', ['paused' => false, 'expected_version' => 1])->assertOk()->assertJsonPath('customer.admin_copy_pause_version', 2);

        $customer->refresh();
        $this->assertFalse($customer->admin_copy_paused);
        $this->assertTrue($customer->copy_paused);
        $this->assertSame(2, AuditEntry::where('user_id', $customer->id)->where('action', 'admin.copy_pause_changed')->count());
        $audit = AuditEntry::where('user_id', $customer->id)->orderBy('id')->firstOrFail();
        $this->assertSame($administrator->id, $audit->context['actor_id']);
        $this->assertSame(['admin_copy_paused' => false, 'admin_copy_pause_version' => 0], $audit->context['before']);
        $this->assertSame(['admin_copy_paused' => true, 'admin_copy_pause_version' => 1], $audit->context['after']);
        $this->assertSame('Verifica del collegamento', $audit->context['reason']);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_a_stale_request_cannot_undo_an_intervening_pause_and_resume_cycle(): void
    {
        $this->administrator();
        $customer = User::factory()->create();
        $path = '/api/v1/admin/customers/'.$customer->id.'/copy-pause';
        $this->patchJson($path, ['paused' => true, 'expected_version' => 0, 'reason' => 'Verifica'])->assertOk();
        $this->patchJson($path, ['paused' => false, 'expected_version' => 1])->assertOk();

        $this->patchJson($path, ['paused' => true, 'expected_version' => 0, 'reason' => 'Vecchia richiesta'])->assertConflict();

        $this->assertFalse($customer->fresh()->admin_copy_paused);
        $this->assertSame(2, $customer->fresh()->admin_copy_pause_version);
        $this->assertDatabaseCount('audit_entries', 2);
    }

    public function test_noop_pause_does_not_increment_the_version_or_create_an_audit_and_self_pause_keeps_admin_access(): void
    {
        $administrator = $this->administrator();
        $path = '/api/v1/admin/customers/'.$administrator->id.'/copy-pause';

        $this->patchJson($path, ['paused' => false, 'expected_version' => 0])->assertOk()->assertJsonPath('changed', false)->assertJsonPath('replayed', false);
        $this->assertDatabaseCount('audit_entries', 0);
        $this->patchJson($path, ['paused' => true, 'expected_version' => 0, 'reason' => 'Pausa delle proprie copie'])->assertOk();

        $this->getJson('/api/v1/admin/customers')->assertOk();
        $this->assertTrue($administrator->fresh()->is_admin);
    }

    public function test_the_customer_cannot_override_the_administrative_hold_through_registration_or_own_pause(): void
    {
        $owner = User::factory()->create(['admin_copy_paused' => true, 'admin_copy_pause_version' => 2]);
        $this->actingAs($owner);

        $this->putJson('/api/v1/copy-pause', ['paused' => false, 'admin_copy_paused' => false, 'admin_copy_pause_version' => 0])->assertOk();

        $this->assertTrue($owner->fresh()->admin_copy_paused);
        $this->assertSame(2, $owner->fresh()->admin_copy_pause_version);
        $new = new User(['name' => 'New customer', 'email' => 'new@example.test', 'password' => 'LongPassword123!', 'admin_copy_paused' => true, 'admin_copy_pause_version' => 7]);
        $this->assertFalse($new->admin_copy_paused);
        $this->assertSame(0, $new->admin_copy_pause_version);
    }

    #[DataProvider('changedActor')]
    public function test_actor_authorization_and_session_are_rechecked_under_lock(string $change, int $status): void
    {
        $administrator = $this->administrator();
        $customer = User::factory()->create();
        $this->app->resolving(AdminCustomers::class, function () use ($administrator, $change): void {
            User::whereKey($administrator->id)->update(match ($change) {
                'role' => ['is_admin' => false], 'email' => ['email_verified_at' => null], 'session' => ['auth_version' => 1],
            });
        });

        $this->patchJson('/api/v1/admin/customers/'.$customer->id.'/copy-pause', ['paused' => true, 'expected_version' => 0, 'reason' => 'Verifica'])->assertStatus($status);

        $this->assertFalse($customer->fresh()->admin_copy_paused);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public static function changedActor(): array
    {
        return ['role_revoked' => ['role', 403], 'email_unverified' => ['email', 403], 'session_revoked' => ['session', 401]];
    }

    public function test_unverified_admin_cannot_mutate_and_csrf_is_required_outside_the_test_bypass(): void
    {
        $administrator = User::factory()->unverified()->create(['is_admin' => true]);
        $customer = User::factory()->create();
        $this->actingAs($administrator)->patchJson('/api/v1/admin/customers/'.$customer->id.'/copy-pause', ['paused' => true, 'expected_version' => 0, 'reason' => 'Verifica'])->assertForbidden();
        $administrator->forceFill(['email_verified_at' => now()])->save();
        $environment = $this->app->environment();
        $this->app->detectEnvironment(fn (): string => 'local');
        try {
            $this->actingAs($administrator)->patchJson('/api/v1/admin/customers/'.$customer->id.'/copy-pause', ['paused' => true, 'expected_version' => 0, 'reason' => 'Verifica'])->assertStatus(419);
        } finally {
            $this->app->detectEnvironment(fn (): string => $environment);
        }
        $this->assertFalse($customer->fresh()->admin_copy_paused);
    }

    #[DataProvider('invalidRequests')]
    public function test_invalid_pause_data_is_rejected_without_state_or_audit_changes(array $data, string $field): void
    {
        $this->administrator();
        $customer = User::factory()->create();

        $this->patchJson('/api/v1/admin/customers/'.$customer->id.'/copy-pause', $data)->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertFalse($customer->fresh()->admin_copy_paused);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public static function invalidRequests(): array
    {
        return [
            'reason_required' => [['paused' => true, 'expected_version' => 0], 'reason'],
            'reason_short' => [['paused' => true, 'expected_version' => 0, 'reason' => 'ab'], 'reason'],
            'version_negative' => [['paused' => false, 'expected_version' => -1], 'expected_version'],
            'version_overflow' => [['paused' => false, 'expected_version' => 4294967295], 'expected_version'],
            'invalid_boolean' => [['paused' => 'yes', 'expected_version' => 0, 'reason' => 'Verifica'], 'paused'],
        ];
    }

    public function test_bad_search_and_cursors_are_rejected_and_missing_customer_is_not_found(): void
    {
        $this->administrator();
        $this->getJson('/api/v1/admin/customers?q=a')->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->getJson('/api/v1/admin/customers?cursor=not-valid-json')->assertUnprocessable()->assertJsonValidationErrors('cursor');
        $this->patchJson('/api/v1/admin/customers/999999/copy-pause', ['paused' => false, 'expected_version' => 0])->assertNotFound();
        $this->assertDatabaseCount('audit_entries', 0);
    }

    #[DataProvider('rollbackProtectedStates')]
    public function test_rollback_cannot_remove_an_administrative_hold_or_its_version_history(bool $paused, int $version): void
    {
        User::factory()->create(['admin_copy_paused' => $paused, 'admin_copy_pause_version' => $version]);
        $migration = require database_path('migrations/2026_12_04_231304_add_administrative_copy_pause_to_users.php');

        try {
            $migration->down();
            $this->fail('The schema rollback must preserve an active administrative hold.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Cannot remove administrative copy pause history or active holds.', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('users', 'admin_copy_paused'));
    }

    public static function rollbackProtectedStates(): array
    {
        return ['active_hold' => [true, 0], 'released_hold_with_history' => [false, 1]];
    }
}
