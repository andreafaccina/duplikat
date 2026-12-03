<?php

namespace Tests\Feature;

use App\Models\BillingCheckout;
use App\Models\BillingPlan;
use App\Models\BillingProviderSetting;
use App\Models\BillingRenewal;
use App\Models\BillingSubscription;
use App\Models\User;
use App\Services\Billing\BillingPayments;
use App\Services\Billing\CheckoutGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class BillingProvidersTest extends TestCase
{
    use RefreshDatabase;

    private function configureStripe(): void
    {
        config(['billing.stripe.mode' => 'test', 'billing.stripe.secret' => 'sk_test_not_a_real_key', 'billing.stripe.webhook_secret' => 'whsec_not_a_real_secret']);
    }

    public function test_all_three_providers_start_disabled_and_cannot_create_a_checkout(): void
    {
        Http::preventStrayRequests();
        $this->configureStripe();
        $this->actingAs(User::factory()->create());
        $response = $this->getJson('/api/v1/billing')->assertOk()->assertJsonCount(3, 'providers')->assertJsonPath('configured', false)->assertJsonPath('entitlement.plan.code', 'free');
        $this->assertSame(['stripe', 'paypal', 'bancasella'], array_column($response->json('providers'), 'code'));
        $this->assertSame(0, BillingProviderSetting::where('enabled', true)->count());
        $plan = BillingPlan::factory()->create();

        foreach (['stripe', 'paypal', 'bancasella'] as $provider) {
            $this->postJson('/api/v1/billing/checkout', ['provider' => $provider, 'plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('billing_checkouts', 0);
    }

    public function test_only_an_administrator_can_switch_provider_availability_and_changes_are_audited(): void
    {
        $this->getJson('/api/v1/admin/billing-providers')->assertUnauthorized();
        $this->actingAs(User::factory()->create());
        $this->patchJson('/api/v1/admin/billing-providers/stripe', ['enabled' => true, 'is_admin' => true])->assertForbidden();
        $this->getJson('/api/v1/admin/billing-providers')->assertForbidden();
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin);
        $this->configureStripe();

        $this->patchJson('/api/v1/admin/billing-providers/stripe', ['enabled' => true])->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('available', true);

        $this->assertDatabaseHas('audit_entries', ['user_id' => $admin->id, 'action' => 'billing.provider_updated']);
        $response = $this->getJson('/api/v1/admin/billing-providers')->assertOk();
        $this->assertStringNotContainsString('sk_test_', $response->getContent());
        $this->assertStringNotContainsString('whsec_', $response->getContent());
        $this->patchJson('/api/v1/admin/billing-providers/unknown', ['enabled' => true])->assertNotFound();
    }

    public function test_unresolved_checkout_with_another_provider_blocks_switch_even_after_local_expiry(): void
    {
        Http::preventStrayRequests();
        $this->configureStripe();
        BillingProviderSetting::where('code', 'stripe')->update(['enabled' => true]);
        $owner = User::factory()->create();
        $plan = BillingPlan::factory()->create();
        $pending = BillingCheckout::factory()->create(['provider' => 'paypal', 'user_id' => $owner->id, 'billing_plan_id' => $plan->id,
            'status' => 'open', 'expires_at' => now()->subHour(), 'stripe_session_id' => null, 'provider_session_id' => 'I-OLDPAYMENT']);
        $this->actingAs($owner);

        $this->postJson('/api/v1/billing/checkout', ['provider' => 'stripe', 'plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()])->assertConflict();
        $this->postJson('/api/v1/billing/checkout', ['provider' => 'stripe', 'plan_id' => $plan->id, 'idempotency_key' => $pending->request_key])->assertConflict();

        Http::assertNothingSent();
        $this->assertDatabaseCount('billing_checkouts', 1);
        $this->getJson('/api/v1/billing')->assertOk()->assertJsonPath('pending_checkout.provider', 'paypal');
    }

    public function test_another_users_pending_checkout_does_not_block_the_authenticated_customer(): void
    {
        $this->configureStripe();
        BillingProviderSetting::where('code', 'stripe')->update(['enabled' => true]);
        BillingCheckout::factory()->create(['provider' => 'paypal', 'status' => 'open']);
        $owner = User::factory()->create();
        $plan = BillingPlan::factory()->create();
        $key = (string) Str::uuid();
        $this->actingAs($owner);
        $this->mock(BillingPayments::class)->shouldReceive('checkout')->once()->with($owner->id, $plan->id, $key)->andReturn('https://checkout.stripe.com/c/pay/cs_test_owner');

        $this->postJson('/api/v1/billing/checkout', ['provider' => 'stripe', 'plan_id' => $plan->id, 'idempotency_key' => $key])->assertOk()->assertJsonPath('url', 'https://checkout.stripe.com/c/pay/cs_test_owner');
    }

    public function test_completed_payment_at_another_provider_cannot_be_replaced_before_subscription_synchronization(): void
    {
        Http::preventStrayRequests();
        $this->configureStripe();
        BillingProviderSetting::where('code', 'stripe')->update(['enabled' => true]);
        $owner = User::factory()->create();
        $plan = BillingPlan::factory()->create();
        BillingCheckout::factory()->create(['provider' => 'paypal', 'user_id' => $owner->id, 'billing_plan_id' => $plan->id,
            'status' => 'completed', 'provider_subscription_id' => 'I-ALREADYPAID', 'stripe_session_id' => null, 'stripe_subscription_id' => null]);
        $this->actingAs($owner);

        $this->postJson('/api/v1/billing/checkout', ['provider' => 'stripe', 'plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()])->assertConflict();

        Http::assertNothingSent();
        $this->assertDatabaseCount('billing_checkouts', 1);
    }

    public function test_known_provider_cancellation_can_finish_only_after_the_paid_window_and_keeps_history(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $plan = BillingPlan::factory()->create();
        $subscription = BillingSubscription::factory()->create(['provider' => 'paypal', 'provider_status' => 'CANCELLED', 'provider_subscription_id' => 'I-CANCELLED',
            'user_id' => $owner->id, 'billing_plan_id' => $plan->id, 'stripe_subscription_id' => null, 'stripe_customer_id' => null, 'stripe_price_id' => null,
            'cancel_at_period_end' => true, 'paid_until' => now()->subSecond()]);
        BillingCheckout::factory()->create(['provider' => 'paypal', 'user_id' => $owner->id, 'billing_plan_id' => $plan->id,
            'provider_subscription_id' => 'I-CANCELLED', 'stripe_subscription_id' => null, 'stripe_session_id' => null, 'status' => 'completed']);

        DB::transaction(function () use ($owner): void {
            User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
            app(CheckoutGuard::class)->assertCanCreate($owner->id);
        });

        $this->assertSame('canceled', $subscription->fresh()->status);
        $this->assertDatabaseHas('billing_checkouts', ['provider' => 'paypal', 'status' => 'completed']);
    }

    public function test_plan_can_enable_distinct_provider_mappings_and_free_cannot_be_charged(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin);
        $plan = BillingPlan::factory()->create();
        $this->patchJson('/api/v1/admin/billing-plans/'.$plan->id, ['paypal_plan_id' => 'P-PLAN123456', 'bancasella_enabled' => true])->assertOk()->assertJsonPath('bancasella_enabled', true);

        $response = $this->getJson('/api/v1/billing')->assertOk();
        $paid = collect($response->json('plans'))->firstWhere('id', $plan->id);
        $this->assertSame(['stripe', 'paypal', 'bancasella'], $paid['supported_providers']);
        $free = BillingPlan::where('code', 'free')->sole();
        $this->patchJson('/api/v1/admin/billing-plans/'.$free->id, ['paypal_plan_id' => 'P-NOTFREE'])->assertUnprocessable();
        $this->patchJson('/api/v1/admin/billing-plans/'.$free->id, ['bancasella_enabled' => true])->assertUnprocessable();
        $this->assertNull($free->fresh()->paypal_plan_id);
        $this->assertFalse($free->fresh()->bancasella_enabled);
    }

    public function test_customer_cannot_redirect_cancellation_to_another_provider_or_user(): void
    {
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create());

        $this->postJson('/api/v1/billing/subscription/cancel', ['user_id' => 999, 'provider' => 'paypal', 'subscription_id' => 'I-FOREIGN'])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_uncertain_axerve_renewal_blocks_a_new_provider_even_after_local_cancellation(): void
    {
        Http::preventStrayRequests();
        $this->configureStripe();
        BillingProviderSetting::where('code', 'stripe')->update(['enabled' => true]);
        $renewal = BillingRenewal::factory()->create(['status' => 'unknown', 'charge_started_at' => now()]);
        $subscription = BillingSubscription::findOrFail($renewal->billing_subscription_id);
        $subscription->update(['status' => 'canceled', 'cancel_at_period_end' => true, 'paid_until' => now()->subSecond()]);
        $this->actingAs(User::findOrFail($renewal->user_id));
        $plan = BillingPlan::factory()->create();

        $this->postJson('/api/v1/billing/checkout', ['provider' => 'stripe', 'plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()])->assertConflict();

        Http::assertNothingSent();
        $this->assertDatabaseCount('billing_checkouts', 0);
    }
}
