<?php

namespace Tests\Feature;

use App\Models\BillingCheckout;
use App\Models\BillingInvoice;
use App\Models\BillingMandate;
use App\Models\BillingPlan;
use App\Models\BillingRenewal;
use App\Models\BillingSubscription;
use App\Models\User;
use App\Services\Billing\AxervePayments;
use App\Services\Billing\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AxerveBillingTest extends TestCase
{
    use RefreshDatabase;

    private bool $pending = false;

    private bool $submitTimeout = false;

    private string $capturedAmount = '19.99';

    private string $state = 'MOV';

    private string $result = 'APPROVED';

    private string $errorCode = '0';

    private ?string $captureError = null;

    private ?string $orderOverride = null;

    private int $createCalls = 0;

    private int $submitCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-31 12:15:00 UTC');
        config(['axerve.mode' => 'sandbox', 'axerve.shop_login' => 'GESPAY12345', 'axerve.api_key' => 'fake_sandbox_key_12345', 'axerve.recurring_enabled' => true, 'app.url' => 'https://duplikat.test']);
    }

    private function scenario(): array
    {
        $owner = User::factory()->create();
        $plan = BillingPlan::factory()->create(['bancasella_enabled' => true, 'monthly_price_cents' => 1999, 'currency' => 'eur']);

        return [$owner, $plan, (string) Str::uuid()];
    }

    private function checkout(User $owner, BillingPlan $plan, string $key): string
    {
        return app(AxervePayments::class)->checkout($owner->id, $plan->id, $key, true, $plan->monthly_price_cents, $plan->currency);
    }

    private function fakeProvider(): void
    {
        Http::preventStrayRequests();
        $baseline = DB::transactionLevel();
        Http::fake(function (Request $request) use ($baseline) {
            $this->assertSame($baseline, DB::transactionLevel(), 'Provider HTTP must not run inside an owner transaction.');
            if ($request->url() === 'https://sandbox.gestpay.net/api/v1/payment/create') {
                $this->createCalls++;

                return Http::response(['error' => ['code' => '0'], 'payload' => ['paymentID' => (string) (19000 + $this->createCalls),
                    'paymentToken' => 'SESSION_TOKEN_123456', 'userRedirect' => ['href' => 'https://sandbox-web.axerve.com/orchestra/checkout/session_'.(19000 + $this->createCalls)]]]);
            }
            if ($request->url() === 'https://sandbox.gestpay.net/api/v1/payment/submit') {
                $this->submitCalls++;
                if ($this->submitTimeout) {
                    throw new ConnectionException('simulated network loss');
                }

                return Http::response(['error' => ['code' => '0'], 'payload' => ['transactionResult' => 'OK']]);
            }
            if (preg_match('#^https://sandbox.gestpay.net/api/v1/payment/detail/([0-9]+)$#', $request->url(), $matches)) {
                $paymentId = $matches[1];
                $checkout = BillingCheckout::where('provider', 'bancasella')->where('provider_session_id', $paymentId)->first();
                $renewal = $checkout ? null : BillingRenewal::where('provider_payment_id', $paymentId)->firstOrFail();

                return Http::response(['error' => ['code' => '0'], 'payload' => [
                    'paymentID' => $paymentId, 'shopTransactionID' => $this->orderOverride ?? $checkout?->checkout_key ?? $renewal->request_key,
                    'transactionResult' => $this->result, 'transactionState' => $this->pending ? 'AUT' : $this->state, 'transactionErrorCode' => $this->errorCode,
                    'currency' => 'EUR', 'token' => 'SERVER_CANONICAL_CARD_TOKEN', 'threeDS' => ['authenticationResult' => ['authenticationStatus' => 'Y']],
                    'events' => [['event' => ['eventtype' => 'MOV', 'eventamount' => $this->capturedAmount, 'eventErrorCode' => $this->captureError]]],
                ]]);
            }

            return Http::response([], 404);
        });
    }

    private function notifyPayment(string $paymentId = '19001'): void
    {
        $this->getJson('/api/billing/axerve/callback?a=GESPAY12345&paymentID='.$paymentId.'&Status=OK&paymentToken=UNTRUSTED_CARD_TOKEN')->assertOk();
    }

    public function test_hosted_first_requires_explicit_price_bound_consent_and_creates_no_rights_before_canonical_capture(): void
    {
        [$owner, $plan, $key] = $this->scenario();
        $this->fakeProvider();

        $url = $this->checkout($owner, $plan, $key);

        $this->assertStringStartsWith('https://sandbox-web.axerve.com/orchestra/checkout/', $url);
        $this->assertDatabaseCount('billing_subscriptions', 0);
        $this->assertSame('axerve-monthly-v1', BillingCheckout::sole()->axerve_consent_version);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/payment/create') && $request['amount'] === '19.99'
            && $request['currency'] === 'EUR' && $request['transDetails']['type'] === '01F' && $request['requestToken'] === 'MASKEDPAN'
            && $request['transDetails']['recurringTransaction']['frequency'] === 28 && $request['shopTransactionID'] === BillingCheckout::sole()->checkout_key
            && $request['responseURLs']['serverNotificationURL'] === 'https://duplikat.test/api/billing/axerve/callback');
        $this->notifyPayment();
        $this->notifyPayment();
        $mandate = BillingMandate::sole();
        $this->assertSame('SERVER_CANONICAL_CARD_TOKEN', $mandate->token);
        $this->assertNotSame($mandate->token, DB::table('billing_mandates')->value('token'));
        $this->assertArrayNotHasKey('token', $mandate->toArray());
        $this->assertSame('2027-02-28 12:15:00', $mandate->next_charge_at->format('Y-m-d H:i:s'));
        $this->assertSame(1, BillingSubscription::count());
        $this->assertSame(1, BillingInvoice::count());
        $this->assertSame($plan->code, app(Entitlements::class)->limits($owner->id)['plan']['code']);
    }

    public function test_price_change_after_consent_is_rejected_without_provider_requests(): void
    {
        [$owner, $plan, $key] = $this->scenario();
        $this->fakeProvider();
        try {
            app(AxervePayments::class)->checkout($owner->id, $plan->id, $key, true, 1899, 'eur');
            $this->fail('A price mismatch must reject consent.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('billing_checkouts', 0);
        $this->expectException(HttpException::class);
        app(AxervePayments::class)->checkout($owner->id, $plan->id, $key, false, 1999, 'eur');
    }

    public function test_callback_status_and_foreign_order_cannot_grant_a_subscription(): void
    {
        [$owner, $plan, $key] = $this->scenario();
        $this->fakeProvider();
        $this->checkout($owner, $plan, $key);
        $this->orderOverride = (string) Str::uuid();

        $this->getJson('/api/billing/axerve/callback?a=GESPAY12345&paymentID=19001&Status=OK')->assertUnprocessable();

        $this->assertDatabaseCount('billing_subscriptions', 0);
        $this->getJson('/api/billing/axerve/callback?a=GESPAY12345&paymentID=99999&Status=OK')->assertNotFound();
        $this->getJson('/api/billing/axerve/callback?a=OTHER&paymentID=19001&Status=OK')->assertUnprocessable();
    }

    public function test_authorization_and_partial_capture_do_not_grant_paid_rights(): void
    {
        [$owner, $plan, $key] = $this->scenario();
        $this->fakeProvider();
        $this->checkout($owner, $plan, $key);
        $this->pending = true;
        $this->notifyPayment();
        $this->assertDatabaseCount('billing_subscriptions', 0);
        $this->pending = false;
        $this->capturedAmount = '19.98';
        $this->getJson('/api/billing/axerve/callback?a=GESPAY12345&paymentID=19001')->assertUnprocessable();
        $this->assertDatabaseCount('billing_subscriptions', 0);
        $this->capturedAmount = '19.99';
        $this->notifyPayment();
        $this->assertSame(1, BillingSubscription::count());
    }

    public function test_monthly_worker_submits_one_mit_and_restores_month_end_anniversary(): void
    {
        [$owner, $plan, $key] = $this->scenario();
        $this->fakeProvider();
        $this->checkout($owner, $plan, $key);
        $this->notifyPayment();
        $this->travelTo('2027-02-28 12:15:00 UTC');

        $this->assertSame(1, app(AxervePayments::class)->renewDue());
        $this->assertSame(0, app(AxervePayments::class)->renewDue());

        $this->assertSame('paid', BillingRenewal::sole()->status);
        $this->assertSame('2027-03-31', BillingSubscription::sole()->paid_until->toDateString());
        $this->assertSame(2, BillingInvoice::count());
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/payment/create') && ($request['transDetails']['type'] ?? '') === '01N'
            && $request['transDetails']['previousTransDetails']['paymentID'] === '19001');
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/payment/submit')
            && $request['paymentTypeDetails']['creditcard']['token'] === 'SERVER_CANONICAL_CARD_TOKEN'
            && $request->hasHeader('PaymentToken', 'SESSION_TOKEN_123456'));
        $this->assertSame(2, $this->createCalls);
    }

    public function test_uncertain_mit_is_reconciled_without_a_second_submit(): void
    {
        [$owner, $plan, $key] = $this->scenario();
        $this->fakeProvider();
        $this->checkout($owner, $plan, $key);
        $this->notifyPayment();
        $this->travelTo('2027-02-28 12:15:00 UTC');
        $this->submitTimeout = true;
        $this->pending = true;
        $this->assertSame(1, app(AxervePayments::class)->renewDue());
        $this->assertSame('unknown', BillingRenewal::sole()->status);
        $this->assertSame('free', app(Entitlements::class)->limits($owner->id)['plan']['code']);
        $this->assertSame(0, app(AxervePayments::class)->renewDue());
        $this->submitTimeout = false;
        $this->pending = false;

        $this->assertSame(0, app(AxervePayments::class)->renewDue());

        $this->assertSame('paid', BillingRenewal::sole()->status);
        $this->assertSame(2, BillingInvoice::count());
        $this->assertSame(1, $this->submitCalls);
    }

    public function test_cancellation_keeps_paid_coverage_and_prevents_future_mit_charges(): void
    {
        [$owner, $plan, $key] = $this->scenario();
        $this->fakeProvider();
        $this->checkout($owner, $plan, $key);
        $this->notifyPayment();

        app(AxervePayments::class)->cancel($owner->id);

        $this->assertSame('cancelled', BillingMandate::sole()->status);
        $this->assertSame($plan->code, app(Entitlements::class)->limits($owner->id)['plan']['code']);
        $this->travelTo('2027-02-28 12:15:00 UTC');
        $this->assertSame(0, app(AxervePayments::class)->renewDue());
        $this->assertSame('free', app(Entitlements::class)->limits($owner->id)['plan']['code']);
        $this->assertSame(1, $this->createCalls);
    }

    public function test_another_provider_pending_checkout_blocks_axerve_even_after_local_expiry(): void
    {
        [$owner, $plan, $key] = $this->scenario();
        BillingCheckout::factory()->create(['user_id' => $owner->id, 'provider' => 'paypal', 'status' => 'creating', 'expires_at' => now()->subHour()]);
        $this->fakeProvider();
        try {
            $this->checkout($owner, $plan, $key);
            $this->fail('An unresolved foreign checkout must prevent a new checkout.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        Http::assertNothingSent();
    }

    public function test_creation_timeout_is_never_blindly_resubmitted(): void
    {
        [$owner, $plan, $key] = $this->scenario();
        Http::preventStrayRequests();
        Http::fake(['https://sandbox.gestpay.net/api/v1/payment/create' => function () {
            $this->createCalls++;
            throw new ConnectionException('simulated network loss');
        }]);
        try {
            $this->checkout($owner, $plan, $key);
            $this->fail('Expected uncertain creation.');
        } catch (HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
        }
        try {
            $this->checkout($owner, $plan, $key);
            $this->fail('Unknown creation must not be sent twice.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('billing_checkouts', 1);
        $this->assertSame(1, $this->createCalls);
    }

    public function test_expired_mandate_is_not_used_for_another_charge(): void
    {
        [$owner, $plan, $key] = $this->scenario();
        $this->fakeProvider();
        $this->checkout($owner, $plan, $key);
        $this->notifyPayment();
        BillingMandate::sole()->update(['agreement_expires_at' => now()->addDay()]);
        $this->travelTo('2027-02-28 12:15:00 UTC');

        $this->assertSame(0, app(AxervePayments::class)->renewDue());

        $this->assertSame('expired', BillingMandate::sole()->status);
        $this->assertSame(1, $this->createCalls);
    }

    public function test_provider_redirect_to_another_host_is_rejected_without_retrying_creation(): void
    {
        [$owner, $plan, $key] = $this->scenario();
        Http::preventStrayRequests();
        Http::fake(['https://sandbox.gestpay.net/api/v1/payment/create' => Http::response(['error' => ['code' => '0'],
            'payload' => ['paymentID' => '19001', 'userRedirect' => ['href' => 'https://attacker.example/orchestra/checkout/session']]])]);
        try {
            $this->checkout($owner, $plan, $key);
            $this->fail('A foreign provider redirect must be rejected.');
        } catch (HttpException $exception) {
            $this->assertSame(502, $exception->getStatusCode());
        }
        $this->assertSame('axerve_creation_requires_review', BillingCheckout::sole()->error_code);
        $this->assertDatabaseCount('billing_subscriptions', 0);
    }

    public function test_known_decline_frees_the_checkout_but_the_same_request_is_not_sent_again(): void
    {
        [$owner, $plan, $key] = $this->scenario();
        $this->fakeProvider();
        $this->checkout($owner, $plan, $key);
        $this->result = 'DECLINED';
        $this->state = 'AUT';
        $this->errorCode = '74';
        $this->notifyPayment();
        $this->assertSame('failed', BillingCheckout::sole()->status);
        try {
            $this->checkout($owner, $plan, $key);
            $this->fail('A terminal request cannot be reused.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->checkout($owner, $plan, (string) Str::uuid());
        $this->assertSame(2, $this->createCalls);
        $this->assertDatabaseCount('billing_subscriptions', 0);
    }

    public function test_failed_capture_diagnostic_does_not_count_as_a_paid_month(): void
    {
        [$owner, $plan, $key] = $this->scenario();
        $this->fakeProvider();
        $this->checkout($owner, $plan, $key);
        $this->captureError = '51';

        $this->getJson('/api/billing/axerve/callback?a=GESPAY12345&paymentID=19001')->assertUnprocessable();

        $this->assertDatabaseCount('billing_subscriptions', 0);
        $this->assertDatabaseCount('billing_invoices', 0);
    }

    public function test_delayed_renewal_does_not_allow_a_later_charge_inside_the_minimum_interval(): void
    {
        [$owner, $plan, $key] = $this->scenario();
        $this->fakeProvider();
        $this->checkout($owner, $plan, $key);
        $this->notifyPayment();
        $this->travelTo('2027-03-05 12:15:00 UTC');
        $this->assertSame(1, app(AxervePayments::class)->renewDue());
        $this->assertSame('2027-03-31', BillingMandate::sole()->next_charge_at->toDateString());
        $this->travelTo('2027-03-31 12:15:00 UTC');

        $this->assertSame(0, app(AxervePayments::class)->renewDue());

        $this->assertSame(2, $this->createCalls);
        $this->travelTo('2027-04-02 12:15:00 UTC');
        $this->assertSame(1, app(AxervePayments::class)->renewDue());
    }

    public function test_worker_recovers_a_captured_first_payment_when_the_callback_was_lost(): void
    {
        [$owner, $plan, $key] = $this->scenario();
        $this->fakeProvider();
        $this->checkout($owner, $plan, $key);
        $this->assertDatabaseCount('billing_subscriptions', 0);

        $this->assertSame(0, app(AxervePayments::class)->renewDue());

        $this->assertSame('completed', BillingCheckout::sole()->status);
        $this->assertSame(1, BillingSubscription::count());
        $this->assertSame(1, $this->createCalls);
    }
}
