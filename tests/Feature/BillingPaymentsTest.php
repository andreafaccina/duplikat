<?php

namespace Tests\Feature;

use App\Models\BillingCheckout;
use App\Models\BillingPlan;
use App\Models\BillingProviderSetting;
use App\Models\BillingSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class BillingPaymentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        BillingProviderSetting::where('code', 'stripe')->update(['enabled' => true]);
        config(['billing.stripe.secret' => 'sk_test_not_a_real_key', 'billing.stripe.webhook_secret' => 'whsec_not_a_real_secret', 'billing.stripe.mode' => 'test', 'billing.stripe.portal_configuration_id' => 'bpc_safe', 'app.url' => 'https://duplikat.test']);
    }

    private function price(BillingPlan $plan, array $changes = []): array
    {
        return [...['id' => $plan->stripe_price_id, 'active' => true, 'currency' => $plan->currency, 'unit_amount' => $plan->monthly_price_cents,
            'type' => 'recurring', 'billing_scheme' => 'per_unit', 'livemode' => false, 'recurring' => ['interval' => 'month', 'interval_count' => 1, 'usage_type' => 'licensed']], ...$changes];
    }

    private function fakeCheckout(BillingPlan $plan): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.stripe.com/v1/prices/'.$plan->stripe_price_id => Http::response($this->price($plan)),
            'https://api.stripe.com/v1/customers' => Http::response(['id' => 'cus_owner', 'livemode' => false]),
            'https://api.stripe.com/v1/checkout/sessions' => function (Request $request) {
                $this->assertSame(1, DB::transactionLevel());
                $this->assertSame('subscription', $request['mode']);
                $this->assertSame('cus_owner', $request['customer']);
                $this->assertSame(1, $request['line_items'][0]['quantity']);
                $this->assertSame(BillingCheckout::sole()->checkout_key, $request['metadata']['checkout_key']);

                return Http::response(['id' => 'cs_test_owner', 'customer' => 'cus_owner', 'mode' => 'subscription', 'livemode' => false, 'url' => 'https://checkout.stripe.com/c/pay/cs_test_owner']);
            },
        ]);
    }

    public function test_billing_routes_require_authenticated_users(): void
    {
        $this->getJson('/api/v1/billing')->assertUnauthorized();
        $this->postJson('/api/v1/billing/checkout')->assertUnauthorized();
        $this->postJson('/api/v1/billing/portal')->assertUnauthorized();
    }

    public function test_checkout_uses_server_price_and_is_idempotent_without_granting_a_subscription(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $plan = BillingPlan::factory()->create();
        $this->actingAs($owner);
        $this->fakeCheckout($plan);
        $request = ['plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid(), 'price' => 'price_attacker', 'amount' => 1, 'user_id' => 999];

        $this->postJson('/api/v1/billing/checkout', $request)->assertOk()->assertJsonPath('url', 'https://checkout.stripe.com/c/pay/cs_test_owner');
        $this->postJson('/api/v1/billing/checkout', $request)->assertOk();

        $checkout = BillingCheckout::sole();
        $this->assertSame($owner->id, $checkout->user_id);
        $this->assertSame($plan->monthly_price_cents, $checkout->plan_snapshot['monthly_price_cents']);
        $this->assertSame('open', $checkout->status);
        $this->assertSame('cus_owner', $owner->fresh()->stripe_customer_id);
        $this->assertDatabaseCount('billing_subscriptions', 0);
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/checkout/sessions') && $request['line_items'][0]['price'] === $plan->stripe_price_id
            && $request->hasHeader('Idempotency-Key', 'duplikat-checkout:'.$checkout->checkout_key));
        $this->getJson('/api/v1/billing')->assertOk()->assertJsonPath('entitlement.plan.code', 'free')->assertJsonPath('pending_checkout.idempotency_key', $checkout->request_key);
    }

    public function test_same_checkout_key_cannot_switch_plans_and_active_subscription_requires_portal(): void
    {
        $owner = User::factory()->create();
        $plan = BillingPlan::factory()->create();
        $other = BillingPlan::factory()->create();
        $checkout = BillingCheckout::factory()->create(['user_id' => $owner->id, 'billing_plan_id' => $plan->id, 'status' => 'open', 'url' => 'https://checkout.stripe.com/c/existing', 'expires_at' => now()->addHour()]);
        $this->actingAs($owner);
        Http::preventStrayRequests();

        $this->postJson('/api/v1/billing/checkout', ['plan_id' => $other->id, 'idempotency_key' => $checkout->request_key])->assertConflict();
        $checkout->update(['status' => 'completed']);
        BillingSubscription::factory()->create(['user_id' => $owner->id, 'billing_plan_id' => $plan->id]);
        $this->postJson('/api/v1/billing/checkout', ['plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()])->assertConflict();
        Http::assertNothingSent();
    }

    public function test_price_mismatch_and_unconfigured_provider_do_not_create_remote_checkout(): void
    {
        $plan = BillingPlan::factory()->create();
        $this->actingAs(User::factory()->create());
        Http::preventStrayRequests();
        Http::fake(['https://api.stripe.com/v1/prices/'.$plan->stripe_price_id => Http::response($this->price($plan, ['unit_amount' => 1]))]);

        $this->postJson('/api/v1/billing/checkout', ['plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();

        $this->assertDatabaseCount('billing_subscriptions', 0);
        Http::assertSentCount(1);
        config(['billing.stripe.secret' => '']);
        $this->postJson('/api/v1/billing/checkout', ['plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()])->assertServiceUnavailable();
    }

    public function test_retry_after_connection_failure_reuses_the_persisted_checkout_identity(): void
    {
        $owner = User::factory()->create(['stripe_customer_id' => 'cus_owner']);
        $plan = BillingPlan::factory()->create();
        $this->actingAs($owner);
        Http::preventStrayRequests();
        $fail = true;
        Http::fake([
            'https://api.stripe.com/v1/prices/'.$plan->stripe_price_id => Http::response($this->price($plan)),
            'https://api.stripe.com/v1/checkout/sessions' => function (Request $request) use (&$fail) {
                return $fail ? Http::failedConnection()($request) : Http::response(['id' => 'cs_test_retried', 'customer' => 'cus_owner', 'mode' => 'subscription', 'livemode' => false, 'url' => 'https://checkout.stripe.com/c/retried']);
            },
        ]);
        $request = ['plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()];
        $this->postJson('/api/v1/billing/checkout', $request)->assertServiceUnavailable()->assertDontSee('sk_test_not_a_real_key');
        $key = BillingCheckout::sole()->checkout_key;
        $fail = false;

        $this->postJson('/api/v1/billing/checkout', $request)->assertOk();

        $this->assertDatabaseCount('billing_checkouts', 1);
        $this->assertSame($key, BillingCheckout::sole()->checkout_key);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/checkout/sessions') && $request->hasHeader('Idempotency-Key', 'duplikat-checkout:'.$key));
    }

    public function test_portal_and_history_are_scoped_to_owner_and_reject_untrusted_urls(): void
    {
        $owner = User::factory()->create(['stripe_customer_id' => 'cus_owner']);
        $foreign = BillingSubscription::factory()->create();
        $this->actingAs($owner);
        Http::preventStrayRequests();
        $safe = true;
        Http::fake(['https://api.stripe.com/v1/billing_portal/configurations/bpc_safe' => Http::response(['id' => 'bpc_safe', 'active' => true, 'livemode' => false, 'features' => ['subscription_update' => ['enabled' => false], 'subscription_cancel' => ['enabled' => true, 'mode' => 'at_period_end']]]),
            'https://api.stripe.com/v1/billing_portal/sessions' => function (Request $request) use (&$safe) {
                $this->assertSame('cus_owner', $request['customer']);
                $this->assertSame('bpc_safe', $request['configuration']);

                return Http::response(['url' => $safe ? 'https://billing.stripe.com/p/session/owner' : 'https://billing.stripe.com.attacker.test/session']);
            }]);
        $this->postJson('/api/v1/billing/portal', ['customer' => $foreign->stripe_customer_id])->assertOk()->assertJsonPath('url', 'https://billing.stripe.com/p/session/owner');
        $this->getJson('/api/v1/billing')->assertOk()->assertJsonPath('subscription', null)->assertJsonMissing(['stripe_customer_id' => 'cus_owner']);
        $safe = false;
        $this->postJson('/api/v1/billing/portal')->assertStatus(502);
        Http::assertSentCount(4);
    }

    public function test_checkout_rejects_missing_input_and_free_plan_without_network_calls(): void
    {
        $this->actingAs(User::factory()->create());
        Http::preventStrayRequests();
        $this->postJson('/api/v1/billing/checkout')->assertUnprocessable()->assertJsonValidationErrors(['plan_id', 'idempotency_key']);
        $free = BillingPlan::where('code', 'free')->sole();
        $this->postJson('/api/v1/billing/checkout', ['plan_id' => $free->id, 'idempotency_key' => (string) Str::uuid()])->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_locally_expired_paid_checkout_waits_for_webhook_and_cannot_create_second_subscription(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create(['stripe_customer_id' => 'cus_owner']);
        $plan = BillingPlan::factory()->create();
        $checkout = BillingCheckout::factory()->create(['user_id' => $owner->id, 'billing_plan_id' => $plan->id, 'stripe_session_id' => 'cs_test_paid', 'status' => 'open', 'expires_at' => now()->subMinute()]);
        $this->actingAs($owner);
        Http::preventStrayRequests();
        Http::fake(['https://api.stripe.com/v1/checkout/sessions/cs_test_paid' => Http::response([
            'id' => 'cs_test_paid', 'customer' => 'cus_owner', 'status' => 'complete', 'subscription' => 'sub_already_paid', 'livemode' => false,
            'metadata' => ['checkout_key' => $checkout->checkout_key],
        ])]);

        $this->postJson('/api/v1/billing/checkout', ['plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()])->assertConflict();

        $this->assertSame('completed', $checkout->fresh()->status);
        $this->assertSame('sub_already_paid', $checkout->fresh()->stripe_subscription_id);
        $this->assertDatabaseCount('billing_checkouts', 1);
        $this->assertDatabaseCount('billing_subscriptions', 0);
        Http::assertSentCount(1);
    }

    public function test_unresolved_creation_after_expiry_remains_blocked_without_starting_payment(): void
    {
        $owner = User::factory()->create();
        $plan = BillingPlan::factory()->create();
        BillingCheckout::factory()->create(['user_id' => $owner->id, 'billing_plan_id' => $plan->id, 'status' => 'creating', 'expires_at' => now()->subMinute()]);
        $this->actingAs($owner);
        Http::preventStrayRequests();

        $this->postJson('/api/v1/billing/checkout', ['plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()])->assertConflict();

        $this->assertDatabaseCount('billing_checkouts', 1);
        Http::assertNothingSent();
    }

    public function test_provider_confirmed_expiry_allows_one_new_checkout(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create(['stripe_customer_id' => 'cus_owner']);
        $plan = BillingPlan::factory()->create();
        $old = BillingCheckout::factory()->create(['user_id' => $owner->id, 'billing_plan_id' => $plan->id, 'stripe_session_id' => 'cs_test_expired', 'status' => 'open', 'expires_at' => now()->subMinute()]);
        $this->actingAs($owner);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.stripe.com/v1/checkout/sessions/cs_test_expired' => Http::response(['id' => 'cs_test_expired', 'customer' => 'cus_owner', 'status' => 'expired', 'livemode' => false, 'metadata' => ['checkout_key' => $old->checkout_key]]),
            'https://api.stripe.com/v1/prices/'.$plan->stripe_price_id => Http::response($this->price($plan)),
            'https://api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_test_new', 'customer' => 'cus_owner', 'mode' => 'subscription', 'livemode' => false, 'url' => 'https://checkout.stripe.com/c/new']),
        ]);

        $this->postJson('/api/v1/billing/checkout', ['plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()])->assertOk()->assertJsonPath('url', 'https://checkout.stripe.com/c/new');

        $this->assertSame('expired', $old->fresh()->status);
        $this->assertSame(1, BillingCheckout::where('status', 'open')->count());
        $this->assertDatabaseCount('billing_checkouts', 2);
        Http::assertSentCount(3);
    }

    public function test_unsafe_portal_configuration_and_missing_webhook_secret_cannot_start_remote_sessions(): void
    {
        $owner = User::factory()->create(['stripe_customer_id' => 'cus_owner']);
        $plan = BillingPlan::factory()->create();
        $this->actingAs($owner);
        Http::preventStrayRequests();
        Http::fake(['https://api.stripe.com/v1/billing_portal/configurations/bpc_safe' => Http::response([
            'id' => 'bpc_safe', 'active' => true, 'livemode' => false,
            'features' => ['subscription_update' => ['enabled' => true], 'subscription_cancel' => ['enabled' => true, 'mode' => 'immediately']],
        ])]);
        $this->postJson('/api/v1/billing/portal')->assertServiceUnavailable();
        Http::assertSentCount(1);
        config(['billing.stripe.webhook_secret' => '']);

        $this->postJson('/api/v1/billing/checkout', ['plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()])->assertServiceUnavailable();
        $this->getJson('/api/v1/billing')->assertOk()->assertJsonPath('configured', false);

        Http::assertSentCount(1);
        $this->assertDatabaseCount('billing_checkouts', 0);
    }
}
