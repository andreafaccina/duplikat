<?php

namespace Tests\Feature;

use App\Models\BillingPlan;
use App\Models\BillingSubscription;
use App\Models\User;
use App\Services\Billing\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BillingPlanTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function paidPlan(array $changes = []): array
    {
        return [...[
            'code' => 'paid-test', 'name' => 'Test paid plan', 'currency' => 'eur',
            'monthly_price_cents' => 100, 'max_copy_pairs' => 4, 'monthly_trade_limit' => 500,
            'active' => true, 'stripe_price_id' => 'price_test_paid',
        ], ...$changes];
    }

    public function test_billing_plan_management_requires_an_administrator(): void
    {
        $this->getJson('/api/v1/admin/billing-plans')->assertUnauthorized();
        $this->actingAs(User::factory()->create());
        $free = BillingPlan::where('code', 'free')->firstOrFail();
        $this->getJson('/api/v1/admin/billing-plans')->assertForbidden();
        $this->postJson('/api/v1/admin/billing-plans', $this->paidPlan())->assertForbidden();
        $this->patchJson('/api/v1/admin/billing-plans/'.$free->id, ['name' => 'Changed'])->assertForbidden();
        $this->assertDatabaseCount('billing_plans', 1);
    }

    public function test_administrator_creates_and_updates_a_paid_plan_with_audit(): void
    {
        $administrator = User::factory()->create(['is_admin' => true]);
        $this->actingAs($administrator);
        $this->getJson('/api/v1/admin/billing-plans')->assertOk()->assertJsonCount(1, 'plans');
        $plan = $this->postJson('/api/v1/admin/billing-plans', $this->paidPlan())->assertCreated()->assertJsonPath('monthly_price_cents', 100)->assertJsonPath('max_copy_pairs', 4)->json();
        $this->patchJson('/api/v1/admin/billing-plans/'.$plan['id'], ['active' => false, 'monthly_trade_limit' => null])->assertOk()->assertJsonPath('active', false)->assertJsonPath('monthly_trade_limit', null);

        $this->assertDatabaseHas('audit_entries', ['user_id' => $administrator->id, 'action' => 'billing.plan_created']);
        $this->assertDatabaseHas('audit_entries', ['user_id' => $administrator->id, 'action' => 'billing.plan_updated']);
    }

    public function test_nullable_limit_means_unlimited_and_plan_input_cannot_promote_an_administrator(): void
    {
        $administrator = User::factory()->create(['is_admin' => true]);
        $this->actingAs($administrator);
        $this->postJson('/api/v1/admin/billing-plans', $this->paidPlan(['monthly_trade_limit' => null, 'user_id' => 999, 'is_admin' => false]))
            ->assertCreated()->assertJsonPath('monthly_trade_limit', null)->assertJsonMissingPath('user_id')->assertJsonMissingPath('is_admin');
        $this->assertTrue($administrator->fresh()->is_admin);
    }

    public function test_plan_validation_rejects_duplicate_ids_unsupported_currency_and_invalid_quotas(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->postJson('/api/v1/admin/billing-plans', $this->paidPlan())->assertCreated();
        $this->postJson('/api/v1/admin/billing-plans', $this->paidPlan())->assertUnprocessable();
        foreach ([['code' => 'unique-code', 'stripe_price_id' => 'price_test_paid'], ['code' => 'other', 'stripe_price_id' => null, 'currency' => 'btc'], ['code' => 'other', 'stripe_price_id' => null, 'max_copy_pairs' => 0], ['code' => 'other', 'stripe_price_id' => null, 'max_copy_pairs' => 101], ['code' => 'other', 'stripe_price_id' => null, 'monthly_trade_limit' => 0], ['code' => 'other', 'stripe_price_id' => null, 'monthly_price_cents' => 0]] as $changes) {
            $this->postJson('/api/v1/admin/billing-plans', $this->paidPlan($changes))->assertUnprocessable();
        }
        $this->assertDatabaseCount('billing_plans', 2);
    }

    public function test_free_plan_code_price_and_availability_are_protected(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $free = BillingPlan::where('code', 'free')->firstOrFail();
        foreach ([['code' => 'renamed'], ['monthly_price_cents' => 100], ['stripe_price_id' => 'price_cannot_charge_free'], ['active' => false], ['active' => 0]] as $changes) {
            $this->patchJson('/api/v1/admin/billing-plans/'.$free->id, $changes)->assertUnprocessable();
        }
        $this->assertSame('free', $free->fresh()->code);
        $this->assertSame(0, $free->fresh()->monthly_price_cents);
        $this->assertTrue($free->fresh()->active);
    }

    public function test_paid_plan_edits_do_not_reprice_or_reduce_an_existing_snapshot(): void
    {
        $administrator = User::factory()->create(['is_admin' => true]);
        $customer = User::factory()->create();
        $plan = BillingPlan::factory()->create(['max_copy_pairs' => 7, 'monthly_trade_limit' => 900]);
        BillingSubscription::factory()->create(['user_id' => $customer->id, 'billing_plan_id' => $plan->id]);
        $this->actingAs($administrator);
        $this->patchJson('/api/v1/admin/billing-plans/'.$plan->id, ['monthly_price_cents' => 200, 'max_copy_pairs' => 1, 'monthly_trade_limit' => 20])->assertOk();

        $limits = app(Entitlements::class)->limits($customer->id);
        $this->assertSame(7, $limits['max_copy_pairs']);
        $this->assertSame(900, $limits['monthly_trade_limit']);
        $this->assertSame(100, $limits['plan']['monthly_price_cents']);
    }

    public function test_registration_cannot_set_privileges_or_expose_payment_customer_identifiers(): void
    {
        $this->postJson('/api/v1/register', ['name' => 'Customer', 'email' => 'customer@example.com', 'password' => 'SecurePassword123!', 'password_confirmation' => 'SecurePassword123!', 'is_admin' => true, 'stripe_customer_id' => 'cus_untrusted'])
            ->assertCreated()->assertJsonMissingPath('user.stripe_customer_id');
        $user = User::where('email', 'customer@example.com')->firstOrFail();
        $this->assertFalse($user->is_admin);
        $this->assertNull($user->stripe_customer_id);
        $user->stripe_customer_id = 'cus_private';
        $user->save();
        $this->actingAs($user);
        $this->getJson('/api/v1/overview')->assertOk()->assertJsonMissingPath('user.stripe_customer_id');
    }

    public function test_cli_grants_and_revokes_existing_users_without_creating_accounts(): void
    {
        $user = User::factory()->create(['email' => 'admin@example.com']);
        $this->artisan('billing:admin', ['email' => 'admin@example.com'])->assertExitCode(0);
        $this->assertTrue($user->fresh()->is_admin);
        $this->artisan('billing:admin', ['email' => 'admin@example.com', '--revoke' => true])->assertExitCode(0);
        $this->assertFalse($user->fresh()->is_admin);
        $this->artisan('billing:admin', ['email' => 'missing@example.com'])->assertExitCode(1);
        $this->assertDatabaseCount('users', 1);
    }
}
