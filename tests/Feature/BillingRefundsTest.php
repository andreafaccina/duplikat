<?php

namespace Tests\Feature;

use App\Models\BillingCheckout;
use App\Models\BillingInvoice;
use App\Models\BillingRefund;
use App\Models\BillingSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class BillingRefundsTest extends TestCase
{
    use RefreshDatabase;

    private int $refundPosts = 0;

    private int $refundAmount = 250;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        config(['billing.stripe.mode' => 'test', 'billing.stripe.secret' => 'sk_test_fake', 'billing.stripe.webhook_secret' => 'whsec_fake_secret',
            'paypal.mode' => 'sandbox', 'paypal.client_id' => 'fake', 'paypal.secret' => 'fake', 'paypal.webhook_id' => 'fake-webhook',
            'axerve.mode' => 'sandbox', 'axerve.shop_login' => 'GESPAY12345', 'axerve.api_key' => 'fake-api-key-long', 'axerve.recurring_enabled' => true]);
    }

    public function test_admin_refund_is_idempotent_and_does_not_change_paid_invoice_subscription_or_usage(): void
    {
        [$admin,$invoice,$subscription] = $this->scenario();
        $this->stripe();
        $key = (string) Str::uuid();
        $this->actingAs($admin)->postJson($this->path($invoice), ['idempotency_key' => $key, 'amount_cents' => 250, 'reason' => 'Customer request'])
            ->assertAccepted()->assertJsonPath('status', 'succeeded')->assertJsonPath('amount_cents', 250)->assertJsonMissingPath('provider_proof');
        $this->postJson($this->path($invoice), ['idempotency_key' => $key, 'amount_cents' => 250, 'reason' => 'Customer request'])->assertAccepted();
        $this->postJson($this->path($invoice), ['idempotency_key' => $key, 'amount_cents' => 251, 'reason' => 'Customer request'])->assertConflict();
        $this->assertSame(1000, $invoice->fresh()->amount_paid);
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertDatabaseCount('billing_refunds', 1);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/refunds')
            && $request->hasHeader('Idempotency-Key', BillingRefund::sole()->refund_key) && $request['amount'] === 250);
        $this->assertSame(1, $this->refundPosts);
    }

    public function test_pending_refund_reserves_the_payment_and_refresh_requires_verified_success(): void
    {
        [$admin,$invoice] = $this->scenario();
        $status = 'pending';
        $this->stripe(function () use (&$status): array {
            return $this->stripeRefund($status);
        });
        $this->actingAs($admin)->postJson($this->path($invoice), $this->input())->assertAccepted()->assertJsonPath('status', 'pending');
        $refund = BillingRefund::sole();
        $this->postJson($this->path($invoice), $this->input(100))->assertConflict();
        $status = 'succeeded';
        $this->postJson('/api/v1/admin/billing-refunds/'.$refund->id.'/refresh')->assertOk()->assertJsonPath('status', 'succeeded');
        $this->assertNotNull($refund->fresh()->confirmed_at);
    }

    public function test_lost_stripe_response_is_reconciled_by_metadata_without_another_refund_post(): void
    {
        [$admin,$invoice] = $this->scenario();
        $this->stripe(null, true);
        $this->actingAs($admin)->postJson($this->path($invoice), $this->input())->assertAccepted()->assertJsonPath('status', 'unknown');
        $refund = BillingRefund::sole();
        $this->postJson('/api/v1/admin/billing-refunds/'.$refund->id.'/refresh')->assertOk()->assertJsonPath('status', 'succeeded');
        $this->assertSame(1, $this->refundPosts);
    }

    public function test_wrong_provider_customer_or_currency_never_sends_a_refund(): void
    {
        [$admin,$invoice] = $this->scenario();
        $this->stripe(null, false, ['customer' => 'cus_foreign']);
        $this->actingAs($admin)->postJson($this->path($invoice), $this->input())->assertUnprocessable();
        $this->assertSame('failed', BillingRefund::sole()->status);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_full_and_partial_reservations_cannot_exceed_the_original_payment(): void
    {
        [$admin,$invoice] = $this->scenario();
        $this->stripe();
        $this->actingAs($admin)->postJson($this->path($invoice), $this->input())->assertAccepted();
        $this->postJson($this->path($invoice), $this->input(751))->assertConflict();
        $this->assertDatabaseCount('billing_refunds', 1);
    }

    public function test_refund_endpoints_require_administrator_authority_and_validate_exact_minor_units(): void
    {
        [$admin,$invoice] = $this->scenario();
        $this->postJson($this->path($invoice), $this->input())->assertUnauthorized();
        $this->actingAs(User::findOrFail($invoice->user_id))->postJson($this->path($invoice), $this->input())->assertForbidden();
        $this->postJson('/api/v1/admin/billing-refunds/999/refresh')->assertForbidden();
        $this->actingAs($admin)->postJson($this->path($invoice), $this->input(0))->assertUnprocessable();
        $this->postJson($this->path($invoice), [...$this->input(), 'amount_cents' => 2.5])->assertUnprocessable();
        $this->postJson($this->path($invoice), [...$this->input(), 'idempotency_key' => 'invalid'])->assertUnprocessable();
        $this->postJson($this->path($invoice), [...$this->input(), 'reason' => '   '])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_paypal_subscription_sale_refund_preserves_pending_until_retrieved_as_completed(): void
    {
        [$admin,$invoice] = $this->scenario('paypal');
        $completed = false;
        Http::fake(['https://api-m.sandbox.paypal.com/*' => function (Request $request) use (&$completed) {
            return Http::response(match (true) {
                str_ends_with($request->url(), '/oauth2/token') => ['access_token' => 'fake-oauth-token', 'token_type' => 'Bearer'],
                str_ends_with($request->url(), '/sale/SALE123') => ['id' => 'SALE123', 'billing_agreement_id' => 'I_SUB123', 'state' => 'completed', 'amount' => ['total' => '10.00', 'currency' => 'EUR']],
                default => ['id' => 'REFUND123', 'sale_id' => 'SALE123', 'invoice_number' => BillingRefund::latest('id')->value('refund_key'),
                    'state' => $completed ? 'completed' : 'pending', 'amount' => ['total' => '2.50', 'currency' => 'EUR']],
            });
        }]);
        $this->actingAs($admin)->postJson($this->path($invoice), $this->input())->assertAccepted()->assertJsonPath('status', 'pending');
        $completed = true;
        $this->postJson('/api/v1/admin/billing-refunds/'.BillingRefund::sole()->id.'/refresh')->assertOk()->assertJsonPath('status', 'succeeded');
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/sale/SALE123/refund')
            && $request['amount']['total'] === '2.50' && $request->hasHeader('PayPal-Request-Id'));
    }

    public function test_axerve_refund_booking_is_pending_until_one_matching_sto_event_is_observed(): void
    {
        [$admin,$invoice,$subscription] = $this->scenario('bancasella');
        $checkout = BillingCheckout::factory()->create(['user_id' => $invoice->user_id, 'provider' => 'bancasella', 'provider_session_id' => '19001', 'status' => 'completed']);
        $confirmed = false;
        Http::fake(['https://sandbox.gestpay.net/api/v1/*' => function (Request $request) use (&$confirmed, $checkout) {
            if (str_ends_with($request->url(), '/payment/refund')) {
                return Http::response(['error' => ['code' => '0'], 'payload' => ['paymentID' => '19001', 'transactionType' => 'refund', 'transactionResult' => 'OK']]);
            }
            $events = [['event' => ['eventtype' => 'MOV', 'eventamount' => '10.00']]];
            if ($confirmed) {
                $events[] = ['event' => ['eventtype' => 'STO', 'eventamount' => '2.50', 'eventID' => 'STO123']];
            }

            return Http::response(['error' => ['code' => '0'], 'payload' => ['paymentID' => '19001', 'shopTransactionID' => $checkout->checkout_key,
                'currency' => 'EUR', 'transactionResult' => 'APPROVED', 'transactionState' => 'MOV', 'transactionErrorCode' => '0', 'events' => $events]]);
        }]);
        $this->actingAs($admin)->postJson($this->path($invoice), $this->input())->assertAccepted()->assertJsonPath('status', 'pending');
        $confirmed = true;
        $this->postJson('/api/v1/admin/billing-refunds/'.BillingRefund::sole()->id.'/refresh')->assertOk()->assertJsonPath('status', 'succeeded');
        $this->assertSame(1, count(Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/payment/refund'))));
        $this->assertSame('paid', $invoice->fresh()->status);
    }

    public function test_full_refund_cannot_be_followed_by_another_refund_and_index_exposes_customer_scoped_totals(): void
    {
        [$admin,$invoice] = $this->scenario();
        $this->refundAmount = 1000;
        $this->stripe();
        $this->actingAs($admin)->postJson($this->path($invoice), $this->input(1000))->assertAccepted()->assertJsonPath('status', 'succeeded');
        $this->postJson($this->path($invoice), $this->input(1))->assertConflict();
        $this->getJson('/api/v1/admin/billing-invoices?user_id='.$invoice->user_id)->assertOk()->assertJsonCount(1, 'invoices')
            ->assertJsonPath('invoices.0.refunded_cents', 1000)->assertJsonPath('invoices.0.reserved_refund_cents', 0)->assertJsonMissingPath('refunds.0.provider_proof');
        $this->getJson('/api/v1/admin/billing-invoices?user_id='.$admin->id)->assertOk()->assertJsonPath('invoices', [])->assertJsonPath('refunds', []);
        $this->actingAs(User::findOrFail($invoice->user_id))->getJson('/api/v1/admin/billing-invoices?user_id='.$invoice->user_id)->assertForbidden();
    }

    public function test_busy_lock_or_revoked_admin_never_sends_provider_requests(): void
    {
        [$admin,$invoice] = $this->scenario();
        $lock = Cache::lock('billing:refund:'.$invoice->id, 120);
        $this->assertTrue($lock->get());
        try {
            $this->actingAs($admin)->postJson($this->path($invoice), $this->input())->assertConflict();
        } finally {
            $lock->release();
        }
        $admin->forceFill(['is_admin' => false])->save();
        $this->postJson($this->path($invoice), $this->input())->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_wrong_amount_or_refund_correlation_stays_unknown_and_cannot_trigger_another_post(): void
    {
        [$admin,$invoice] = $this->scenario();
        $this->stripe(fn () => [...$this->stripeRefund(), 'metadata' => ['duplikat_refund' => 'foreign-refund-key']]);
        $input = $this->input();
        $this->actingAs($admin)->postJson($this->path($invoice), $input)->assertAccepted()->assertJsonPath('status', 'unknown');
        $this->postJson($this->path($invoice), $input)->assertAccepted()->assertJsonPath('status', 'unknown');
        $this->assertSame(1, $this->refundPosts);
        $this->assertNull(BillingRefund::sole()->confirmed_at);
    }

    public function test_axerve_timeout_requires_readonly_reconciliation_and_ambiguous_sto_totals_stay_unknown(): void
    {
        [$admin,$invoice] = $this->scenario('bancasella');
        $checkout = BillingCheckout::factory()->create(['user_id' => $invoice->user_id, 'provider' => 'bancasella', 'provider_session_id' => '19001', 'status' => 'completed']);
        $after = false;
        $posts = 0;
        Http::fake(['https://sandbox.gestpay.net/api/v1/*' => function (Request $request) use (&$after, &$posts, $checkout) {
            if ($request->method() === 'POST') {
                $posts++;
                $after = true;
                throw new ConnectionException('private-bank-error');
            }
            $events = [['event' => ['eventtype' => 'MOV', 'eventamount' => '10.00']]];
            if ($after) {
                $events[] = ['event' => ['eventtype' => 'STO', 'eventamount' => '3.00', 'eventID' => 'STO_OTHER']];
            }

            return Http::response(['error' => ['code' => '0'], 'payload' => ['paymentID' => '19001', 'shopTransactionID' => $checkout->checkout_key,
                'currency' => 'EUR', 'transactionResult' => 'APPROVED', 'transactionState' => 'MOV', 'transactionErrorCode' => '0', 'events' => $events]]);
        }]);
        $this->actingAs($admin)->postJson($this->path($invoice), $this->input())->assertAccepted()->assertJsonPath('status', 'unknown')->assertDontSee('private-bank-error');
        $this->postJson('/api/v1/admin/billing-refunds/'.BillingRefund::sole()->id.'/refresh')->assertOk()->assertJsonPath('status', 'unknown');
        $this->assertSame(1, $posts);
        $this->assertNull(BillingRefund::sole()->confirmed_at);
    }

    private function scenario(string $provider = 'stripe'): array
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $owner = User::factory()->create();
        $subscription = BillingSubscription::factory()->create(['user_id' => $owner->id, 'provider' => $provider, 'provider_subscription_id' => $provider === 'paypal' ? 'I_SUB123' : 'sub_owner',
            'provider_customer_id' => 'cus_owner', 'stripe_subscription_id' => $provider === 'stripe' ? 'sub_owner' : null, 'stripe_customer_id' => $provider === 'stripe' ? 'cus_owner' : null]);
        $invoice = BillingInvoice::factory()->create(['user_id' => $owner->id, 'billing_subscription_id' => $subscription->id, 'provider' => $provider,
            'provider_invoice_id' => match ($provider) {
                'stripe' => 'in_owner','paypal' => 'SALE123','bancasella' => '19001'
            }, 'amount_paid' => 1000, 'currency' => 'eur']);

        return [$admin, $invoice, $subscription];
    }

    private function stripe(?callable $refundResponse = null, bool $lost = false, array $invoiceChanges = []): void
    {
        Http::fake(['https://api.stripe.com/v1/*' => function (Request $request) use ($refundResponse, $lost, $invoiceChanges) {
            if ($request->method() === 'POST') {
                $this->refundPosts++;
                if ($lost) {
                    throw new ConnectionException('private-provider-error');
                }

                return Http::response($refundResponse ? $refundResponse() : $this->stripeRefund());
            }

            return Http::response(match (true) {
                str_contains($request->url(), '/invoices/') => ['id' => 'in_owner', 'customer' => 'cus_owner', 'subscription' => 'sub_owner', 'status' => 'paid', 'amount_paid' => 1000, 'currency' => 'eur', 'payment_intent' => 'pi_owner', ...$invoiceChanges],
                str_contains($request->url(), '/payment_intents/') => ['id' => 'pi_owner', 'customer' => 'cus_owner', 'currency' => 'eur', 'status' => 'succeeded', 'amount_received' => 1000, 'latest_charge' => 'ch_owner'],
                str_contains($request->url(), '/charges/') => ['id' => 'ch_owner', 'customer' => 'cus_owner', 'payment_intent' => 'pi_owner', 'currency' => 'eur', 'paid' => true, 'captured' => true, 'amount_captured' => 1000, 'amount_refunded' => 0],
                str_contains($request->url(), '/refunds?') => ['data' => [[...$this->stripeRefund(), 'metadata' => ['duplikat_refund' => BillingRefund::sole()->refund_key]]], 'has_more' => false],
                default => $refundResponse ? $refundResponse() : $this->stripeRefund(),
            });
        }]);
    }

    private function stripeRefund(string $status = 'succeeded'): array
    {
        return ['id' => 're_refund', 'charge' => 'ch_owner', 'currency' => 'eur', 'amount' => $this->refundAmount, 'status' => $status,
            'metadata' => ['duplikat_refund' => BillingRefund::latest('id')->value('refund_key')]];
    }

    private function input(int $amount = 250): array
    {
        return ['idempotency_key' => (string) Str::uuid(), 'amount_cents' => $amount, 'reason' => 'Customer request'];
    }

    private function path(BillingInvoice $invoice): string
    {
        return '/api/v1/admin/billing-invoices/'.$invoice->id.'/refunds';
    }
}
