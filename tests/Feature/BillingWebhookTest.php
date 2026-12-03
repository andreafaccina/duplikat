<?php

namespace Tests\Feature;

use App\Models\BillingCheckout;
use App\Models\BillingInvoice;
use App\Models\BillingPlan;
use App\Models\BillingSubscription;
use App\Models\BillingWebhookEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class BillingWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.stripe.secret' => 'sk_test_not_a_real_key', 'billing.stripe.webhook_secret' => 'whsec_not_a_real_secret', 'billing.stripe.mode' => 'test']);
    }

    private function checkout(): BillingCheckout
    {
        $this->freezeTime();
        $user = User::factory()->create(['stripe_customer_id' => 'cus_owner']);

        return BillingCheckout::factory()->create(['user_id' => $user->id, 'status' => 'open', 'stripe_session_id' => 'cs_test_owner', 'expires_at' => now()->addHour()]);
    }

    private function invoice(BillingCheckout $checkout, array $changes = []): array
    {
        return [...['id' => 'in_paid', 'customer' => 'cus_owner', 'parent' => ['subscription_details' => ['subscription' => 'sub_owner']],
            'currency' => $checkout->plan_snapshot['currency'], 'amount_paid' => $checkout->plan_snapshot['monthly_price_cents'], 'status' => 'paid', 'livemode' => false,
            'status_transitions' => ['paid_at' => now()->getTimestamp()], 'hosted_invoice_url' => 'https://invoice.stripe.com/i/paid',
            'lines' => ['data' => [['pricing' => ['price_details' => ['price' => $checkout->plan_snapshot['stripe_price_id']]], 'quantity' => 1, 'period' => ['end' => now()->addMonth()->getTimestamp()]]]]], ...$changes];
    }

    private function subscription(BillingCheckout $checkout, array $changes = []): array
    {
        $plan = $checkout->plan_snapshot;

        return [...['id' => 'sub_owner', 'customer' => 'cus_owner', 'status' => 'active', 'livemode' => false, 'metadata' => ['checkout_key' => $checkout->checkout_key],
            'cancel_at_period_end' => false, 'items' => ['has_more' => false, 'data' => [['quantity' => 1, 'current_period_end' => now()->addMonth()->getTimestamp(),
                'price' => ['id' => $plan['stripe_price_id'], 'active' => true, 'currency' => $plan['currency'], 'unit_amount' => $plan['monthly_price_cents'], 'type' => 'recurring',
                    'billing_scheme' => 'per_unit', 'livemode' => false, 'recurring' => ['interval' => 'month', 'interval_count' => 1, 'usage_type' => 'licensed']]]]],
            'latest_invoice' => $this->invoice($checkout)], ...$changes];
    }

    private function event(BillingCheckout $checkout, string $id = 'evt_created', string $type = 'customer.subscription.created', array $changes = []): array
    {
        return [...['id' => $id, 'type' => $type, 'created' => now()->getTimestamp(), 'livemode' => false,
            'data' => ['object' => ['id' => 'sub_owner', 'customer' => 'cus_owner', 'metadata' => ['checkout_key' => $checkout->checkout_key]]]], ...$changes];
    }

    private function deliver(array $event, ?string $signature = null, ?int $signedAt = null): TestResponse
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $at = $signedAt ?? now()->getTimestamp();
        $signature ??= 't='.$at.',v1='.hash_hmac('sha256', $at.'.'.$body, config('billing.stripe.webhook_secret'));

        return $this->call('POST', '/api/billing/stripe/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $signature], $body);
    }

    public function test_webhook_rejects_bad_expired_and_wrong_mode_signatures_before_network_or_writes(): void
    {
        $checkout = $this->checkout();
        Http::preventStrayRequests();
        $event = $this->event($checkout);
        $this->deliver($event, 't='.now()->getTimestamp().',v1='.str_repeat('0', 64))->assertBadRequest();
        $this->deliver($event, signedAt: now()->subMinutes(6)->getTimestamp())->assertBadRequest();
        $this->deliver([...$event, 'livemode' => true])->assertBadRequest();
        $this->assertDatabaseCount('billing_webhook_events', 0);
        $this->assertDatabaseCount('billing_subscriptions', 0);
        Http::assertNothingSent();
    }

    public function test_paid_canonical_subscription_activates_once_and_preserves_immutable_plan_limits(): void
    {
        $checkout = $this->checkout();
        $remote = $this->subscription($checkout, ['cancel_at_period_end' => true]);
        BillingPlan::findOrFail($checkout->billing_plan_id)->update(['max_copy_pairs' => 99, 'monthly_trade_limit' => null]);
        Http::preventStrayRequests();
        Http::fake(['https://api.stripe.com/v1/subscriptions/sub_owner*' => function () use ($remote) {
            $this->assertSame(1, DB::transactionLevel());

            return Http::response($remote);
        }]);
        $event = $this->event($checkout);

        $this->deliver($event)->assertNoContent();
        $this->deliver($event)->assertNoContent();

        $subscription = BillingSubscription::sole();
        $this->assertSame('active', $subscription->status);
        $this->assertTrue($subscription->cancel_at_period_end);
        $this->assertSame($checkout->plan_snapshot['max_copy_pairs'], $subscription->plan_snapshot['max_copy_pairs']);
        $this->assertSame(now()->addMonth()->getTimestamp(), $subscription->paid_until->getTimestamp());
        $this->assertSame('completed', $checkout->fresh()->status);
        $this->assertDatabaseCount('billing_invoices', 1);
        $this->assertDatabaseHas('billing_webhook_events', ['stripe_event_id' => 'evt_created', 'status' => 'processed']);
        Http::assertSentCount(1);
        $this->actingAs(User::findOrFail($checkout->user_id))->getJson('/api/v1/billing')->assertOk()->assertJsonPath('entitlement.plan.code', $checkout->plan_snapshot['code']);
    }

    public function test_checkout_completion_and_active_status_do_not_grant_unpaid_subscription(): void
    {
        $checkout = $this->checkout();
        Http::preventStrayRequests();
        $remote = $this->subscription($checkout, ['latest_invoice' => $this->invoice($checkout, ['status' => 'open', 'amount_paid' => 0])]);
        Http::fake(['https://api.stripe.com/v1/subscriptions/sub_owner*' => Http::response($remote)]);
        $event = $this->event($checkout, 'evt_checkout', 'checkout.session.completed', ['data' => ['object' => ['id' => 'cs_test_owner', 'customer' => 'cus_owner', 'subscription' => 'sub_owner', 'metadata' => ['checkout_key' => $checkout->checkout_key]]]]);

        $this->deliver($event)->assertNoContent();

        $this->assertNull(BillingSubscription::sole()->paid_until);
        $this->actingAs(User::findOrFail($checkout->user_id))->getJson('/api/v1/billing')->assertOk()->assertJsonPath('entitlement.plan.code', 'free');
        Http::assertSentCount(1);
    }

    public function test_paid_window_cannot_exceed_the_confirmed_invoice_period(): void
    {
        $checkout = $this->checkout();
        $end = now()->addDays(3)->getTimestamp();
        $invoice = $this->invoice($checkout);
        $invoice['lines']['data'][0]['period']['end'] = $end;
        Http::preventStrayRequests();
        Http::fake(['https://api.stripe.com/v1/subscriptions/sub_owner*' => Http::response($this->subscription($checkout, ['latest_invoice' => $invoice]))]);

        $this->deliver($this->event($checkout))->assertNoContent();

        $this->assertSame($end, BillingSubscription::sole()->paid_until->getTimestamp());
        Http::assertSentCount(1);
    }

    public function test_wrong_customer_and_wrong_canonical_price_do_not_activate_entitlements(): void
    {
        $checkout = $this->checkout();
        Http::preventStrayRequests();
        $event = $this->event($checkout);
        $event['data']['object']['customer'] = 'cus_foreign';
        $this->deliver($event)->assertUnprocessable();
        $this->assertDatabaseCount('billing_subscriptions', 0);
        Http::assertNothingSent();
        $remote = $this->subscription($checkout);
        $remote['items']['data'][0]['price']['id'] = 'price_foreign';
        Http::fake(['https://api.stripe.com/v1/subscriptions/sub_owner*' => Http::response($remote)]);

        $this->deliver($this->event($checkout, 'evt_price'))->assertUnprocessable();

        $this->assertNull(BillingSubscription::sole()->paid_until);
        $this->assertSame('received', BillingWebhookEvent::where('stripe_event_id', 'evt_price')->sole()->status);
        Http::assertSentCount(1);
    }

    public function test_failed_renewal_and_cancellation_downgrade_without_replaying_older_activation(): void
    {
        $checkout = $this->checkout();
        $state = $this->subscription($checkout);
        Http::preventStrayRequests();
        Http::fake(['https://api.stripe.com/v1/subscriptions/sub_owner*' => function () use (&$state) {
            return Http::response($state);
        },
            'https://api.stripe.com/v1/invoices/in_failed' => function () use (&$state) {
                return Http::response($state['latest_invoice']);
            }]);
        $created = $this->event($checkout);
        $this->deliver($created)->assertNoContent();
        $this->travel(2)->seconds();
        $state['status'] = 'past_due';
        $state['latest_invoice'] = $this->invoice($checkout, ['id' => 'in_failed', 'status' => 'open', 'amount_paid' => 0]);
        $failed = $this->event($checkout, 'evt_failed', 'invoice.payment_failed', ['data' => ['object' => ['id' => 'in_failed', 'customer' => 'cus_owner', 'parent' => ['subscription_details' => ['subscription' => 'sub_owner']]]]]);
        $this->deliver($failed)->assertNoContent();
        $this->assertSame('past_due', BillingSubscription::sole()->status);
        $this->actingAs(User::findOrFail($checkout->user_id))->getJson('/api/v1/billing')->assertOk()->assertJsonPath('entitlement.plan.code', 'free');
        $this->travel(2)->seconds();
        $state['status'] = 'canceled';
        $this->deliver($this->event($checkout, 'evt_cancelled', 'customer.subscription.deleted'))->assertNoContent();
        $this->deliver([...$created, 'id' => 'evt_delayed_old_activation'])->assertNoContent();
        $this->assertSame('canceled', BillingSubscription::sole()->status);
        Http::assertSentCount(4);
    }

    public function test_newer_webhook_fences_a_canonical_response_already_in_flight(): void
    {
        $checkout = $this->checkout();
        $calls = 0;
        $active = $this->subscription($checkout);
        Http::preventStrayRequests();
        Http::fake(['https://api.stripe.com/v1/subscriptions/sub_owner*' => function () use ($checkout, &$calls, $active) {
            $calls++;
            if ($calls === 1) {
                $this->deliver($this->event($checkout, 'evt_newer_cancel', 'customer.subscription.deleted', ['created' => now()->getTimestamp() + 1]))->assertNoContent();

                return Http::response($active);
            }

            return Http::response($this->subscription($checkout, ['status' => 'canceled', 'latest_invoice' => null]));
        }]);

        $this->deliver($this->event($checkout))->assertNoContent();

        $subscription = BillingSubscription::sole();
        $this->assertSame('canceled', $subscription->status);
        $this->assertNull($subscription->paid_until);
        $this->assertSame(2, $subscription->sync_version);
        Http::assertSentCount(2);
    }

    public function test_conflicting_event_replay_cannot_mutate_an_existing_subscription(): void
    {
        $checkout = $this->checkout();
        Http::preventStrayRequests();
        Http::fake(['https://api.stripe.com/v1/subscriptions/sub_owner*' => Http::response($this->subscription($checkout))]);
        $this->deliver($this->event($checkout))->assertNoContent();
        $changed = $this->event($checkout);
        $changed['data']['object']['status'] = 'changed';
        $this->deliver($changed)->assertConflict();
        $this->assertDatabaseCount('billing_subscriptions', 1);
        Http::assertSentCount(1);
    }

    public function test_network_failure_can_be_retried_without_duplicate_invoices_or_activation(): void
    {
        $checkout = $this->checkout();
        $calls = 0;
        Http::preventStrayRequests();
        Http::fake(['https://api.stripe.com/v1/subscriptions/sub_owner*' => function (Request $request) use (&$calls, $checkout) {
            if (++$calls === 1) {
                return Http::failedConnection()($request);
            }

            return Http::response($this->subscription($checkout));
        }]);
        $event = $this->event($checkout);
        $this->deliver($event)->assertServiceUnavailable();
        $this->assertNull(BillingSubscription::sole()->paid_until);

        $this->deliver($event)->assertNoContent();

        $this->assertDatabaseCount('billing_subscriptions', 1);
        $this->assertDatabaseCount('billing_invoices', 1);
        $this->assertSame('processed', BillingWebhookEvent::sole()->status);
        Http::assertSentCount(2);
    }

    public function test_untrusted_invoice_link_is_omitted_from_owner_history(): void
    {
        $checkout = $this->checkout();
        Http::preventStrayRequests();
        $invoice = $this->invoice($checkout, ['hosted_invoice_url' => 'javascript:alert(1)']);
        Http::fake(['https://api.stripe.com/v1/subscriptions/sub_owner*' => Http::response($this->subscription($checkout, ['latest_invoice' => $invoice]))]);

        $this->deliver($this->event($checkout))->assertNoContent();

        $this->assertNull(BillingInvoice::sole()->hosted_invoice_url);
        Http::assertSentCount(1);
    }

    public function test_late_paid_invoice_is_recorded_without_restoring_canceled_subscription(): void
    {
        $checkout = $this->checkout();
        $state = $this->subscription($checkout);
        $historical = $this->invoice($checkout, ['id' => 'in_historical']);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.stripe.com/v1/subscriptions/sub_owner*' => function () use (&$state) {
                return Http::response($state);
            },
            'https://api.stripe.com/v1/invoices/in_historical' => Http::response($historical),
        ]);
        $this->deliver($this->event($checkout))->assertNoContent();
        $created = now()->getTimestamp();
        $this->travel(2)->seconds();
        $state['status'] = 'canceled';
        $this->deliver($this->event($checkout, 'evt_cancelled', 'customer.subscription.deleted'))->assertNoContent();
        $version = BillingSubscription::sole()->sync_version;

        $this->deliver($this->event($checkout, 'evt_old_invoice', 'invoice.paid', ['created' => $created,
            'data' => ['object' => ['id' => 'in_historical', 'customer' => 'cus_owner', 'parent' => ['subscription_details' => ['subscription' => 'sub_owner']]]],
        ]))->assertNoContent();

        $this->assertDatabaseHas('billing_invoices', ['stripe_invoice_id' => 'in_historical', 'status' => 'paid']);
        $this->assertSame('canceled', BillingSubscription::sole()->status);
        $this->assertSame($version, BillingSubscription::sole()->sync_version);
        Http::assertSentCount(3);
    }
}
