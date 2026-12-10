<?php

namespace Tests\Feature;

use App\Models\BillingCheckout;
use App\Models\BillingInvoice;
use App\Models\BillingPlan;
use App\Models\BillingProviderSetting;
use App\Models\BillingSubscription;
use App\Models\BillingWebhookEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PayPalBillingTest extends TestCase
{
    use RefreshDatabase;

    private array $remote = [];

    private array $transactions = [];

    private bool $validSignature = true;

    private bool $cancelCalled = false;

    private array $remotePlan = [];

    private bool $loseCreateReply = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config(['paypal.mode' => 'sandbox', 'paypal.client_id' => 'paypal_test_client', 'paypal.secret' => 'paypal_test_secret',
            'paypal.webhook_id' => 'WEBHOOK_TEST_ID', 'app.url' => 'https://duplikat.test']);
        BillingProviderSetting::where('code', 'paypal')->update(['enabled' => true]);
    }

    private function fixture(): array
    {
        $owner = User::factory()->create();
        $plan = BillingPlan::factory()->create(['paypal_plan_id' => 'P-TESTPLAN123', 'monthly_price_cents' => 1999]);
        $this->actingAs($owner);
        $this->remotePlan = ['id' => $plan->paypal_plan_id, 'status' => 'ACTIVE', 'quantity_supported' => false,
            'billing_cycles' => [['tenure_type' => 'REGULAR', 'sequence' => 1, 'total_cycles' => 0,
                'frequency' => ['interval_unit' => 'MONTH', 'interval_count' => 1],
                'pricing_scheme' => ['fixed_price' => ['value' => '19.99', 'currency_code' => 'EUR']]]],
            'payment_preferences' => ['auto_bill_outstanding' => false, 'setup_fee' => ['value' => '0.00', 'currency_code' => 'EUR']]];
        $baseline = DB::transactionLevel();
        Http::preventStrayRequests();
        Http::fake([
            'https://api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'paypal_test_token', 'token_type' => 'Bearer']),
            'https://api-m.sandbox.paypal.com/v1/billing/plans/P-TESTPLAN123' => fn () => Http::response($this->remotePlan),
            'https://api-m.sandbox.paypal.com/v1/billing/subscriptions' => function (Request $request) use ($baseline): mixed {
                $this->assertSame($baseline, DB::transactionLevel());
                $checkout = BillingCheckout::where('provider', 'paypal')->sole();
                $this->assertSame($checkout->checkout_key, $request['custom_id']);
                $this->assertSame('P-TESTPLAN123', $request['plan_id']);
                $this->assertFalse(isset($request['plan']));
                $this->assertTrue($request->hasHeader('PayPal-Request-Id', $checkout->checkout_key));
                $this->remote = ['id' => 'I-SUBSCRIPTION123', 'status' => 'APPROVAL_PENDING', 'plan_id' => 'P-TESTPLAN123',
                    'custom_id' => $checkout->checkout_key, 'quantity' => '1', 'plan_overridden' => false,
                    'links' => [['rel' => 'approve', 'href' => 'https://www.sandbox.paypal.com/webapps/billing/subscriptions?ba_token=BA-TEST']]];
                if ($this->loseCreateReply) {
                    $this->loseCreateReply = false;
                    throw new ConnectionException('Simulated network interruption.');
                }

                return Http::response($this->remote, 201);
            },
            'https://api-m.sandbox.paypal.com/v1/billing/subscriptions/I-SUBSCRIPTION123/cancel' => function () use ($baseline): mixed {
                $this->assertSame($baseline, DB::transactionLevel());
                $this->cancelCalled = true;
                $this->remote['status'] = 'CANCELLED';
                unset($this->remote['billing_info']['next_billing_time']);

                return Http::response('', 204);
            },
            'https://api-m.sandbox.paypal.com/v1/billing/subscriptions/I-SUBSCRIPTION123/transactions*' => fn () => Http::response(['transactions' => $this->transactions, 'total_items' => count($this->transactions), 'total_pages' => 1]),
            'https://api-m.sandbox.paypal.com/v1/billing/subscriptions/I-SUBSCRIPTION123' => fn () => Http::response($this->remote),
            'https://api-m.sandbox.paypal.com/v1/notifications/verify-webhook-signature' => function (Request $request) use ($baseline): mixed {
                $this->assertSame($baseline, DB::transactionLevel());
                $this->assertSame('WEBHOOK_TEST_ID', $request['webhook_id']);

                return Http::response(['verification_status' => $this->validSignature ? 'SUCCESS' : 'FAILURE']);
            },
        ]);

        return [$owner, $plan];
    }

    private function checkout(BillingPlan $plan, ?string $key = null): string
    {
        $key ??= (string) Str::uuid();
        $this->postJson('/api/v1/billing/checkout', ['provider' => 'paypal', 'plan_id' => $plan->id, 'idempotency_key' => $key,
            'amount' => '0.01', 'customer' => 'attacker'])->assertOk()->assertJsonPath('url', 'https://www.sandbox.paypal.com/webapps/billing/subscriptions?ba_token=BA-TEST');

        return $key;
    }

    private function paid(): void
    {
        $this->remote['status'] = 'ACTIVE';
        $this->remote['subscriber'] = ['payer_id' => 'PAYER12345678'];
        $this->remote['billing_info'] = ['next_billing_time' => now()->addMonthNoOverflow()->toIso8601String()];
        $this->transactions = [['id' => 'SALE12345', 'status' => 'COMPLETED', 'time' => now()->toIso8601String(),
            'amount_with_breakdown' => ['gross_amount' => ['value' => '19.99', 'currency_code' => 'EUR']]]];
    }

    private function event(string $type = 'BILLING.SUBSCRIPTION.ACTIVATED', string $eventId = 'WH-EVENT123', array $changes = []): array
    {
        return [...['id' => $eventId, 'event_type' => $type, 'create_time' => now()->toIso8601String(),
            'resource' => $type === 'PAYMENT.SALE.COMPLETED' ? ['id' => 'SALE12345', 'billing_agreement_id' => 'I-SUBSCRIPTION123'] : ['id' => 'I-SUBSCRIPTION123']], ...$changes];
    }

    private function webhook(array $event): TestResponse
    {
        return $this->withHeaders(['PayPal-Auth-Algo' => 'SHA256withRSA', 'PayPal-Cert-Url' => 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-TEST',
            'PayPal-Transmission-Id' => 'TRANSMISSION_TEST', 'PayPal-Transmission-Sig' => 'test-signature',
            'PayPal-Transmission-Time' => now()->toIso8601String()])->postJson('/api/billing/paypal/webhook', $event);
    }

    public function test_checkout_uses_verified_server_plan_and_is_idempotent_without_granting_rights(): void
    {
        [$owner, $plan] = $this->fixture();
        $key = $this->checkout($plan);
        $this->checkout($plan, $key);
        $this->assertDatabaseCount('billing_checkouts', 1);
        $this->assertDatabaseCount('billing_subscriptions', 0);
        $this->assertSame($owner->id, BillingCheckout::sole()->user_id);
        $this->assertSame(1999, BillingCheckout::sole()->plan_snapshot['monthly_price_cents']);
        Http::assertSentCount(5);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'attacker'));
    }

    public function test_paid_webhook_activates_once_with_canonical_transaction_evidence(): void
    {
        [, $plan] = $this->fixture();
        $this->checkout($plan);
        $this->paid();

        $this->webhook($this->event('PAYMENT.SALE.COMPLETED'))->assertNoContent();
        $this->webhook($this->event('PAYMENT.SALE.COMPLETED'))->assertNoContent();

        $subscription = BillingSubscription::sole();
        $this->assertSame('paypal', $subscription->provider);
        $this->assertSame('active', $subscription->status);
        $this->assertSame(now()->addMonthNoOverflow()->getTimestamp(), $subscription->paid_until->getTimestamp());
        $this->assertNull($subscription->stripe_subscription_id);
        $this->assertSame(1, BillingInvoice::count());
        $this->assertSame(1999, BillingInvoice::sole()->amount_paid);
        $this->assertSame('processed', BillingWebhookEvent::sole()->status);
    }

    public function test_active_subscription_without_completed_payment_keeps_free_entitlements(): void
    {
        [, $plan] = $this->fixture();
        $this->checkout($plan);
        $this->paid();
        $this->transactions = [];

        $this->webhook($this->event())->assertNoContent();

        $this->assertNull(BillingSubscription::sole()->paid_until);
        $this->assertDatabaseCount('billing_invoices', 0);
    }

    public function test_invalid_verification_and_missing_headers_cannot_change_rights(): void
    {
        [, $plan] = $this->fixture();
        $this->checkout($plan);
        $this->validSignature = false;
        $this->webhook($this->event())->assertBadRequest();
        $this->assertDatabaseCount('billing_webhook_events', 0);
        $this->assertDatabaseCount('billing_subscriptions', 0);
        $this->flushHeaders();
        $this->postJson('/api/billing/paypal/webhook', $this->event())->assertBadRequest();
    }

    public function test_wrong_amount_or_subscription_owner_binding_cannot_activate_paid_access(): void
    {
        [, $plan] = $this->fixture();
        $this->checkout($plan);
        $this->paid();
        $this->transactions[0]['amount_with_breakdown']['gross_amount']['value'] = '0.01';
        $this->webhook($this->event())->assertUnprocessable();
        $this->assertNull(BillingSubscription::sole()->paid_until);
        $this->transactions[0]['amount_with_breakdown']['gross_amount']['value'] = '19.99';
        $this->remote['custom_id'] = 'foreign-checkout';
        $this->webhook($this->event(eventId: 'WH-EVENT124'))->assertUnprocessable();
        $this->assertNull(BillingSubscription::sole()->paid_until);
    }

    public function test_cancel_stops_future_billing_and_preserves_already_paid_window(): void
    {
        [, $plan] = $this->fixture();
        $this->checkout($plan);
        $this->paid();
        $this->webhook($this->event())->assertNoContent();
        $until = BillingSubscription::sole()->paid_until;

        $this->postJson('/api/v1/billing/subscription/cancel')->assertOk();

        $subscription = BillingSubscription::sole();
        $this->assertTrue($this->cancelCalled);
        $this->assertSame('CANCELLED', $subscription->provider_status);
        $this->assertTrue($subscription->cancel_at_period_end);
        $this->assertSame('active', $subscription->status);
        $this->assertTrue($subscription->paid_until->equalTo($until));
    }

    public function test_expired_local_checkout_does_not_authorize_another_subscription(): void
    {
        [, $plan] = $this->fixture();
        $this->checkout($plan);
        $this->paid();
        $this->travel(2)->hours();

        $this->postJson('/api/v1/billing/checkout', ['provider' => 'paypal', 'plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()])->assertConflict();

        $this->assertDatabaseCount('billing_checkouts', 1);
        Http::assertSentCount(3);
    }

    public function test_mismatched_remote_plan_is_rejected_before_subscription_creation(): void
    {
        [, $plan] = $this->fixture();
        $this->remotePlan['billing_cycles'][0]['frequency']['interval_unit'] = 'YEAR';

        $this->postJson('/api/v1/billing/checkout', ['provider' => 'paypal', 'plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();

        Http::assertSentCount(2);
        $this->assertDatabaseCount('billing_subscriptions', 0);
    }

    public function test_paypal_plan_cannot_aggregate_outstanding_balances_into_the_next_charge(): void
    {
        [, $plan] = $this->fixture();
        $this->remotePlan['payment_preferences']['auto_bill_outstanding'] = true;

        $this->postJson('/api/v1/billing/checkout', ['provider' => 'paypal', 'plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();

        Http::assertSentCount(2);
        $this->assertDatabaseCount('billing_subscriptions', 0);
    }

    public function test_disabled_provider_refuses_new_checkout_without_contacting_paypal(): void
    {
        [, $plan] = $this->fixture();
        BillingProviderSetting::where('code', 'paypal')->update(['enabled' => false]);

        $this->postJson('/api/v1/billing/checkout', ['provider' => 'paypal', 'plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();

        Http::assertNothingSent();
    }

    public function test_lost_creation_reply_preserves_nonce_and_requires_same_request_key(): void
    {
        [, $plan] = $this->fixture();
        $key = (string) Str::uuid();
        $this->loseCreateReply = true;
        $this->postJson('/api/v1/billing/checkout', ['provider' => 'paypal', 'plan_id' => $plan->id, 'idempotency_key' => $key])->assertServiceUnavailable();
        $nonce = BillingCheckout::sole()->checkout_key;
        $this->postJson('/api/v1/billing/checkout', ['provider' => 'paypal', 'plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()])->assertConflict();

        $this->checkout($plan, $key);

        $this->assertSame($nonce, BillingCheckout::sole()->checkout_key);
        $this->assertDatabaseCount('billing_checkouts', 1);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/billing/subscriptions') && $request->hasHeader('PayPal-Request-Id', $nonce));
    }

    public function test_disabling_paypal_does_not_prevent_payment_confirmation_or_cancellation(): void
    {
        [, $plan] = $this->fixture();
        $this->checkout($plan);
        $this->paid();
        BillingProviderSetting::where('code', 'paypal')->update(['enabled' => false]);
        $this->remotePlan['status'] = 'INACTIVE';

        $this->webhook($this->event())->assertNoContent();
        $this->postJson('/api/v1/billing/subscription/cancel')->assertOk();

        $this->assertTrue(BillingSubscription::sole()->cancel_at_period_end);
        $this->assertTrue(BillingSubscription::sole()->paid_until->isFuture());
    }

    public function test_late_old_payment_is_recorded_without_undoing_cancellation(): void
    {
        [, $plan] = $this->fixture();
        $this->checkout($plan);
        $this->paid();
        $this->webhook($this->event())->assertNoContent();
        $this->postJson('/api/v1/billing/subscription/cancel')->assertOk();
        $subscription = BillingSubscription::sole();
        $version = $subscription->sync_version;
        $until = $subscription->paid_until;
        $this->transactions = [['id' => 'SALE_OLDER', 'status' => 'COMPLETED', 'time' => now()->subMonthNoOverflow()->toIso8601String(),
            'amount_with_breakdown' => ['gross_amount' => ['value' => '19.99', 'currency_code' => 'EUR']]]];

        $this->webhook($this->event('PAYMENT.SALE.COMPLETED', 'WH-OLD123', ['create_time' => now()->subMonthNoOverflow()->toIso8601String(),
            'resource' => ['id' => 'SALE_OLDER', 'billing_agreement_id' => 'I-SUBSCRIPTION123']]))->assertNoContent();

        $this->assertDatabaseCount('billing_invoices', 2);
        $this->assertSame($version, $subscription->fresh()->sync_version);
        $this->assertTrue($subscription->fresh()->cancel_at_period_end);
        $this->assertTrue($subscription->fresh()->paid_until->equalTo($until));
    }

    public function test_customer_cannot_cancel_another_users_subscription(): void
    {
        [, $plan] = $this->fixture();
        $this->checkout($plan);
        $this->paid();
        $this->webhook($this->event())->assertNoContent();
        $this->actingAs(User::factory()->create());

        $this->postJson('/api/v1/billing/subscription/cancel', ['subscription_id' => BillingSubscription::sole()->id])->assertNotFound();

        $this->assertFalse($this->cancelCalled);
        $this->assertFalse(BillingSubscription::sole()->cancel_at_period_end);
    }

    public function test_failed_payment_with_zero_captured_amount_suspends_paid_entitlements(): void
    {
        [, $plan] = $this->fixture();
        $this->checkout($plan);
        $this->paid();
        $this->webhook($this->event())->assertNoContent();
        $this->remote['status'] = 'SUSPENDED';
        $this->transactions = [['id' => 'SALE_FAILED', 'status' => 'FAILED', 'time' => now()->toIso8601String(),
            'amount_with_breakdown' => ['gross_amount' => ['value' => '0.00', 'currency_code' => 'EUR']]]];

        $this->webhook($this->event('BILLING.SUBSCRIPTION.PAYMENT.FAILED', 'WH-FAILED123'))->assertNoContent();

        $this->assertSame('past_due', BillingSubscription::sole()->status);
        $this->assertDatabaseHas('billing_invoices', ['provider' => 'paypal', 'provider_invoice_id' => 'SALE_FAILED', 'status' => 'failed', 'amount_paid' => 0]);
    }

    public function test_cancelled_subscription_without_payment_evidence_still_blocks_a_second_purchase(): void
    {
        [, $plan] = $this->fixture();
        $this->checkout($plan);
        $this->paid();
        $this->transactions = [];
        $this->webhook($this->event())->assertNoContent();

        $this->postJson('/api/v1/billing/subscription/cancel')->assertOk();
        $this->postJson('/api/v1/billing/checkout', ['provider' => 'paypal', 'plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid()])->assertConflict();

        $this->assertSame('incomplete', BillingSubscription::sole()->status);
        $this->assertSame('CANCELLED', BillingSubscription::sole()->provider_status);
    }

    public function test_refund_evidence_preserves_the_original_payment_and_immutable_receipt(): void
    {
        [, $plan] = $this->fixture();
        $this->checkout($plan);
        $this->paid();
        $this->webhook($this->event())->assertNoContent();
        $invoice = BillingInvoice::sole();
        $paidAt = $invoice->paid_at;
        foreach (['PARTIALLY_REFUNDED', 'REFUNDED'] as $index => $status) {
            $this->transactions[0]['status'] = $status;
            $this->webhook($this->event('BILLING.SUBSCRIPTION.UPDATED', 'WH-REFUND'.$index))->assertNoContent();
            $this->assertSame(1999, $invoice->fresh()->amount_paid);
            $this->assertSame($status === 'PARTIALLY_REFUNDED' ? 'paid' : 'refunded', $invoice->fresh()->status);
            $this->assertTrue($invoice->fresh()->paid_at->equalTo($paidAt));
            $this->assertDatabaseHas('billing_receipts', ['billing_invoice_id' => $invoice->id, 'amount_cents' => 1999]);
        }
    }
}
