<?php

namespace Tests\Feature;

use App\Jobs\DeliverBillingReceipt;
use App\Models\BillingPlan;
use App\Models\BillingPlanChange;
use App\Models\BillingProviderSetting;
use App\Models\BillingSubscription;
use App\Models\BillingUsagePeriod;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Services\Billing\PlanChanges;
use App\Services\Billing\StripeWebhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class BillingLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Queue::fake();
        Http::preventStrayRequests();
        BillingProviderSetting::whereIn('code', ['stripe', 'paypal', 'bancasella'])->update(['enabled' => true]);
        config(['billing.stripe.secret' => 'sk_test_not_a_real_key', 'billing.stripe.webhook_secret' => 'whsec_not_a_real_secret', 'billing.stripe.mode' => 'test']);
    }

    private function scenario(): array
    {
        $owner = User::factory()->create(['stripe_customer_id' => 'cus_owner']);
        $old = BillingPlan::factory()->create(['monthly_price_cents' => 1000, 'max_copy_pairs' => 2, 'monthly_trade_limit' => 100]);
        $target = BillingPlan::factory()->create(['monthly_price_cents' => 2000, 'max_copy_pairs' => 5, 'monthly_trade_limit' => 500]);
        $subscription = BillingSubscription::factory()->create(['user_id' => $owner->id, 'billing_plan_id' => $old->id,
            'stripe_subscription_id' => 'sub_owner', 'stripe_customer_id' => 'cus_owner', 'provider_subscription_id' => 'sub_owner']);

        return [$owner, $old, $target, $subscription];
    }

    private function price(BillingPlan $plan): array
    {
        return ['id' => $plan->stripe_price_id, 'active' => true, 'currency' => 'eur', 'unit_amount' => $plan->monthly_price_cents, 'type' => 'recurring',
            'billing_scheme' => 'per_unit', 'livemode' => false, 'recurring' => ['interval' => 'month', 'interval_count' => 1, 'usage_type' => 'licensed']];
    }

    private function remote(BillingPlan $plan, ?array $invoice = null, bool $pending = false): array
    {
        return ['id' => 'sub_owner', 'customer' => 'cus_owner', 'status' => 'active', 'livemode' => false, 'collection_method' => 'charge_automatically',
            'pending_update' => $pending ? ['expires_at' => now()->addHour()->timestamp] : null,
            'items' => ['has_more' => false, 'data' => [['id' => 'si_owner', 'quantity' => 1, 'price' => $this->price($plan), 'current_period_end' => now()->addMonth()->timestamp]]], 'latest_invoice' => $invoice];
    }

    private function invoice(BillingPlan $old, BillingPlan $target, string $status = 'paid', int $total = 500): array
    {
        $line = fn (BillingPlan $plan, int $amount): array => ['pricing' => ['price_details' => ['price' => $plan->stripe_price_id]],
            'parent' => ['subscription_item_details' => ['proration' => true]], 'quantity' => 1, 'amount' => $amount, 'currency' => 'eur',
            'period' => ['start' => now()->timestamp, 'end' => now()->addMonth()->timestamp]];

        return ['id' => 'in_change', 'customer' => 'cus_owner', 'subscription' => 'sub_owner', 'currency' => 'eur', 'billing_reason' => 'subscription_update',
            'total' => $total, 'amount_due' => max(0, $total), 'amount_paid' => $status === 'paid' ? max(0, $total) : 0,
            'amount_remaining' => $status === 'paid' ? 0 : max(0, $total), 'status' => $status, 'created' => now()->timestamp,
            'status_transitions' => ['paid_at' => $status === 'paid' ? now()->timestamp : null],
            'lines' => ['has_more' => false, 'data' => [$line($old, -500), $line($target, $total + 500)]]];
    }

    public function test_quote_never_changes_rights_and_confirmed_proration_atomically_changes_limits_without_resetting_usage(): void
    {
        [$owner, $old, $target, $subscription] = $this->scenario();
        $usage = BillingUsagePeriod::factory()->create(['user_id' => $owner->id, 'period_start' => now()->startOfMonth()->toDateString(), 'consumed_count' => 70, 'reserved_count' => 3]);
        Http::fake(['*/subscriptions/sub_owner' => fn (Request $request) => Http::response($request->method() === 'GET' ? $this->remote($old) : $this->remote($target, $this->invoice($old, $target))),
            '*/prices/*' => Http::response($this->price($target)), '*/invoices/create_preview' => Http::response($this->invoice($old, $target, 'draft'))]);
        $this->actingAs($owner);
        $quote = $this->postJson('/api/v1/billing/plan-changes/quote', ['plan_id' => $target->id])->assertOk()->json('change');
        $this->assertSame($old->id, $subscription->fresh()->billing_plan_id);
        $key = (string) Str::uuid();
        $body = ['quote_id' => $quote['id'], 'plan_id' => $target->id, 'idempotency_key' => $key, 'consent_amount_cents' => 500, 'consent_currency' => 'eur'];
        $this->postJson('/api/v1/billing/plan-changes', $body)->assertOk()->assertJsonPath('change.status', 'applied');
        $this->postJson('/api/v1/billing/plan-changes', $body)->assertOk()->assertJsonPath('change.status', 'applied');
        $this->assertSame($target->id, $subscription->fresh()->billing_plan_id);
        $this->assertSame(70, $usage->fresh()->consumed_count);
        $this->assertSame(3, $usage->fresh()->reserved_count);
        $this->assertSame(427, app(Entitlements::class)->summary($owner->id)['remaining']);
        Queue::assertPushed(DeliverBillingReceipt::class, 1);
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/subscriptions/sub_owner')
            && $request['payment_behavior'] === 'pending_if_incomplete' && $request['proration_behavior'] === 'always_invoice'
            && $request->hasHeader('Idempotency-Key', 'duplikat-plan-change:'.BillingPlanChange::sole()->change_key));
    }

    public function test_unpaid_change_keeps_old_rights_and_explicit_refresh_requires_payment_and_target_item_proof(): void
    {
        [$owner, $old, $target, $subscription] = $this->scenario();
        $paid = false;
        Http::fake(['*/subscriptions/sub_owner*' => function (Request $request) use (&$paid, $old, $target) {
            return Http::response($request->method() === 'GET' && BillingPlanChange::count() === 0 ? $this->remote($old) : $this->remote($paid ? $target : $old, $this->invoice($old, $target, $paid ? 'paid' : 'open'), ! $paid));
        },
            '*/prices/*' => Http::response($this->price($target)), '*/invoices/create_preview' => Http::response($this->invoice($old, $target, 'draft'))]);
        $this->actingAs($owner);
        $change = app(PlanChanges::class)->quote($owner->id, $target->id);
        app(PlanChanges::class)->store($owner->id, $change->id, $target->id, (string) Str::uuid(), 500, 'eur');
        $this->assertSame('awaiting_payment', $change->fresh()->status);
        $this->assertSame($old->id, $subscription->fresh()->billing_plan_id);
        $this->postJson('/api/v1/billing/plan-changes/'.$change->id.'/refresh')->assertOk()->assertJsonPath('change.status', 'awaiting_payment');
        $paid = true;
        $this->postJson('/api/v1/billing/plan-changes/'.$change->id.'/refresh')->assertOk()->assertJsonPath('change.status', 'applied');
        $this->assertSame($target->id, $subscription->fresh()->billing_plan_id);
    }

    public function test_quote_expiry_version_change_and_cross_owner_never_submit_a_change(): void
    {
        [$owner, $old, $target, $subscription] = $this->scenario();
        $change = BillingPlanChange::factory()->create(['user_id' => $owner->id, 'billing_subscription_id' => $subscription->id, 'billing_plan_id' => $target->id]);
        $body = ['quote_id' => $change->id, 'plan_id' => $target->id, 'idempotency_key' => (string) Str::uuid(), 'consent_amount_cents' => 50, 'consent_currency' => 'eur'];
        $this->actingAs(User::factory()->create())->postJson('/api/v1/billing/plan-changes', $body)->assertNotFound();
        $this->actingAs($owner);
        $subscription->increment('sync_version');
        $this->postJson('/api/v1/billing/plan-changes', $body)->assertConflict();
        $subscription->update(['sync_version' => 0]);
        $this->travel(16)->minutes();
        $this->postJson('/api/v1/billing/plan-changes', $body)->assertConflict();
        Http::assertNothingSent();
    }

    public function test_uncertain_submission_is_never_replayed_as_another_charge(): void
    {
        [$owner, $old, $target, $subscription] = $this->scenario();
        $change = BillingPlanChange::factory()->create(['user_id' => $owner->id, 'billing_subscription_id' => $subscription->id, 'billing_plan_id' => $target->id, 'provider_item_id' => 'si_owner']);
        Http::fake(['*/subscriptions/sub_owner' => Http::failedConnection()]);
        $body = ['quote_id' => $change->id, 'plan_id' => $target->id, 'idempotency_key' => (string) Str::uuid(), 'consent_amount_cents' => 50, 'consent_currency' => 'eur'];
        $this->actingAs($owner)->postJson('/api/v1/billing/plan-changes', $body)->assertServiceUnavailable();
        $this->postJson('/api/v1/billing/plan-changes', $body)->assertOk()->assertJsonPath('change.status', 'unknown');
        $this->assertSame($old->id, $subscription->fresh()->billing_plan_id);
        Http::assertSentCount(1);
    }

    public function test_paid_zero_credit_downgrade_keeps_paid_until_and_existing_usage(): void
    {
        [$owner, $old, $target, $subscription] = $this->scenario();
        $target->update(['monthly_price_cents' => 500, 'monthly_trade_limit' => 50, 'max_copy_pairs' => 1]);
        $paidUntil = $subscription->paid_until;
        BillingUsagePeriod::factory()->create(['user_id' => $owner->id, 'period_start' => now()->startOfMonth()->toDateString(), 'consumed_count' => 70]);
        Http::fake(['*/subscriptions/sub_owner' => fn (Request $request) => Http::response($request->method() === 'GET' ? $this->remote($old) : $this->remote($target, $this->invoice($old, $target, 'paid', -250))),
            '*/prices/*' => Http::response($this->price($target)), '*/invoices/create_preview' => Http::response($this->invoice($old, $target, 'draft', -250))]);
        $change = app(PlanChanges::class)->quote($owner->id, $target->id);
        $result = app(PlanChanges::class)->store($owner->id, $change->id, $target->id, (string) Str::uuid(), 0, 'eur');
        $this->assertSame('applied', $result->status);
        $this->assertTrue($subscription->fresh()->paid_until->equalTo($paidUntil));
        $this->assertSame(0, app(Entitlements::class)->summary($owner->id)['remaining']);
    }

    public function test_lifecycle_routes_require_authentication_and_verified_email(): void
    {
        $this->postJson('/api/v1/billing/plan-changes/quote', ['plan_id' => 1])->assertUnauthorized();
        $this->actingAs(User::factory()->unverified()->create())->postJson('/api/v1/billing/plan-changes/quote', ['plan_id' => 1])->assertForbidden();
        Http::assertNothingSent();
    }

    #[DataProvider('replacementProviders')]
    public function test_replacements_discontinue_the_old_renewal_but_never_charge_or_change_rights_before_expiry(string $provider): void
    {
        [$owner, $old, $target, $subscription] = $this->scenario();
        config(['paypal.client_id' => 'client_fixture', 'paypal.secret' => 'secret_fixture', 'paypal.webhook_id' => 'WEBHOOK_FIXTURE', 'paypal.mode' => 'sandbox',
            'axerve.mode' => 'sandbox', 'axerve.shop_login' => 'SHOP_FIXTURE', 'axerve.api_key' => 'not_a_real_api_key', 'axerve.recurring_enabled' => true]);
        $target->update(['paypal_plan_id' => 'P-TARGET', 'bancasella_enabled' => true]);
        $snapshot = [...$old->snapshot(), 'paypal_plan_id' => 'P-ORIGINAL', 'checkout_key' => 'checkout_original'];
        $subscription->update(['provider' => $provider, 'provider_subscription_id' => 'I-ORIGINAL', 'provider_customer_id' => 'PAYER_FIXTURE', 'plan_snapshot' => $snapshot]);
        Http::fake(['*/v1/oauth2/token' => Http::response(['access_token' => 'token_fixture', 'token_type' => 'Bearer']),
            '*/v1/billing/subscriptions/I-ORIGINAL' => Http::response(['id' => 'I-ORIGINAL', 'plan_id' => 'P-ORIGINAL', 'custom_id' => 'checkout_original', 'status' => 'CANCELLED', 'subscriber' => ['payer_id' => 'PAYER_FIXTURE']])]);
        $this->actingAs($owner);
        $change = app(PlanChanges::class)->quote($owner->id, $target->id);
        $result = app(PlanChanges::class)->store($owner->id, $change->id, $target->id, (string) Str::uuid(), $target->monthly_price_cents, 'eur');
        $this->assertSame('scheduled', $result->status);
        $this->assertSame($old->id, $subscription->fresh()->billing_plan_id);
        $this->assertTrue($subscription->fresh()->cancel_at_period_end);
        $this->postJson('/api/v1/billing/checkout', ['plan_id' => $target->id, 'provider' => $provider, 'idempotency_key' => (string) Str::uuid(),
            'consent_recurring' => true, 'consent_amount_cents' => $target->monthly_price_cents, 'consent_currency' => 'eur'])->assertConflict();
        $this->travelTo($subscription->paid_until->addSecond());
        $this->assertSame('awaiting_checkout', app(PlanChanges::class)->refresh($owner->id, $change->id)->status);
        DB::transaction(fn () => app(PlanChanges::class)->assertCheckout($owner->id, $target->id, $provider));
        $this->assertDatabaseCount('billing_checkouts', 0);
        $this->assertDatabaseCount('billing_receipts', 0);
        if ($provider === 'paypal') {
            Http::assertSentCount(2);
        } else {
            Http::assertNothingSent();
        }
    }

    public static function replacementProviders(): array
    {
        return [['paypal'], ['bancasella']];
    }

    public function test_webhook_can_apply_a_pending_proration_without_extending_the_already_paid_period(): void
    {
        [$owner, $old, $target, $subscription] = $this->scenario();
        $period = $subscription->paid_until;
        $change = BillingPlanChange::factory()->create(['user_id' => $owner->id, 'billing_subscription_id' => $subscription->id, 'billing_plan_id' => $target->id,
            'provider_item_id' => 'si_owner', 'status' => 'awaiting_payment', 'submitted_at' => now(), 'amount_due_cents' => 500, 'quoted_total_cents' => 500]);
        $invoice = $this->invoice($old, $target);
        Http::fake(['*/subscriptions/sub_owner*' => Http::response($this->remote($target, $invoice)), '*/invoices/in_change' => Http::response($invoice)]);
        $body = json_encode(['id' => 'evt_change', 'type' => 'invoice.paid', 'livemode' => false, 'created' => now()->timestamp,
            'data' => ['object' => ['id' => 'in_change', 'subscription' => 'sub_owner', 'customer' => 'cus_owner']]], JSON_THROW_ON_ERROR);
        $signature = 't='.now()->timestamp.',v1='.hash_hmac('sha256', now()->timestamp.'.'.$body, config('billing.stripe.webhook_secret'));
        app(StripeWebhook::class)->handle($body, $signature);
        app(StripeWebhook::class)->handle($body, $signature);
        $this->assertSame('applied', $change->fresh()->status);
        $this->assertTrue($subscription->fresh()->paid_until->equalTo($period));
        $this->assertDatabaseCount('billing_invoices', 1);
        Queue::assertPushed(DeliverBillingReceipt::class, 1);
    }

    public function test_mismatched_proration_payment_remains_uncertain_and_never_grants_new_limits(): void
    {
        [$owner, $old, $target, $subscription] = $this->scenario();
        $change = BillingPlanChange::factory()->create(['user_id' => $owner->id, 'billing_subscription_id' => $subscription->id, 'billing_plan_id' => $target->id, 'provider_item_id' => 'si_owner']);
        Http::fake(['*/subscriptions/sub_owner' => Http::response($this->remote($target, $this->invoice($old, $target)))]);
        $this->actingAs($owner)->postJson('/api/v1/billing/plan-changes', ['plan_id' => $target->id, 'quote_id' => $change->id,
            'idempotency_key' => (string) Str::uuid(), 'consent_amount_cents' => 50, 'consent_currency' => 'eur'])->assertStatus(502);
        $this->assertSame('unknown', $change->fresh()->status);
        $this->assertSame($old->id, $subscription->fresh()->billing_plan_id);
        $this->assertDatabaseCount('billing_receipts', 0);
    }

    #[DataProvider('concurrentSubscriptionChanges')]
    public function test_a_stale_provider_reply_cannot_override_a_newer_subscription_state(array $changes): void
    {
        [$owner, $old, $target, $subscription] = $this->scenario();
        $change = BillingPlanChange::factory()->create(['user_id' => $owner->id, 'billing_subscription_id' => $subscription->id, 'billing_plan_id' => $target->id,
            'provider_item_id' => 'si_owner', 'status' => 'awaiting_payment', 'submitted_at' => now(), 'amount_due_cents' => 500, 'quoted_total_cents' => 500]);
        Http::fake(['*/subscriptions/sub_owner*' => function () use ($subscription, $changes, $old, $target) {
            $subscription->update($changes);

            return Http::response($this->remote($target, $this->invoice($old, $target)));
        }]);
        $this->actingAs($owner)->postJson('/api/v1/billing/plan-changes/'.$change->id.'/refresh')->assertConflict();
        $this->assertSame('awaiting_payment', $change->fresh()->status);
        $this->assertSame($old->id, $subscription->fresh()->billing_plan_id);
        $this->assertDatabaseCount('billing_receipts', 0);
    }

    public static function concurrentSubscriptionChanges(): array
    {
        return ['version' => [['sync_version' => 1]], 'cancelled renewal' => [['cancel_at_period_end' => true]], 'suspended' => [['status' => 'past_due']]];
    }

    public function test_json_object_key_order_does_not_change_frozen_plan_identity_but_scalar_types_do(): void
    {
        [$owner, $old, $target, $subscription] = $this->scenario();
        $target->refresh();
        $subscription->update(['provider' => 'bancasella', 'cancel_at_period_end' => true, 'paid_until' => now()->subSecond()]);
        $change = BillingPlanChange::factory()->create(['user_id' => $owner->id, 'billing_subscription_id' => $subscription->id, 'billing_plan_id' => $target->id,
            'provider' => 'bancasella', 'status' => 'awaiting_checkout', 'effective_at' => $subscription->paid_until,
            'target_snapshot' => array_reverse($target->snapshot(), true)]);
        DB::transaction(fn () => app(PlanChanges::class)->assertCheckout($owner->id, $target->id, 'bancasella'));
        $this->assertSame('awaiting_checkout', $change->fresh()->status);
        $change->update(['target_snapshot' => [...array_reverse($target->snapshot(), true), 'monthly_price_cents' => (string) $target->monthly_price_cents]]);
        try {
            DB::transaction(fn () => app(PlanChanges::class)->assertCheckout($owner->id, $target->id, 'bancasella'));
            $this->fail('A string price must not match an integer price.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('billing_checkouts', 0);
        Http::assertNothingSent();
    }

    public function test_a_canonical_void_invoice_with_no_payment_or_pending_update_releases_the_change_and_preserves_old_rights(): void
    {
        [$owner, $old, $target, $subscription] = $this->scenario();
        $paidUntil = $subscription->paid_until;
        $change = BillingPlanChange::factory()->create(['user_id' => $owner->id, 'billing_subscription_id' => $subscription->id, 'billing_plan_id' => $target->id,
            'provider_item_id' => 'si_owner', 'status' => 'awaiting_payment', 'submitted_at' => now(), 'amount_due_cents' => 500, 'quoted_total_cents' => 500]);
        Http::fake(['*/subscriptions/sub_owner*' => Http::response($this->remote($old, $this->invoice($old, $target, 'void'))),
            '*/prices/*' => Http::response($this->price($target)), '*/invoices/create_preview' => Http::response($this->invoice($old, $target, 'draft'))]);
        $this->actingAs($owner)->postJson('/api/v1/billing/plan-changes/'.$change->id.'/refresh')->assertOk()->assertJsonPath('change.status', 'cancelled');
        $this->assertSame($old->id, $subscription->fresh()->billing_plan_id);
        $this->assertTrue($subscription->fresh()->paid_until->equalTo($paidUntil));
        $this->postJson('/api/v1/billing/plan-changes/quote', ['plan_id' => $target->id])->assertOk()->assertJsonPath('change.status', 'quoted');
        $this->assertDatabaseCount('billing_receipts', 0);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/subscriptions/sub_owner'));
    }

    #[DataProvider('unprovenVoidedChanges')]
    public function test_a_void_invoice_never_releases_the_change_without_matching_zero_payment_and_old_plan_proof(string $case): void
    {
        [$owner, $old, $target, $subscription] = $this->scenario();
        $change = BillingPlanChange::factory()->create(['user_id' => $owner->id, 'billing_subscription_id' => $subscription->id, 'billing_plan_id' => $target->id,
            'provider_item_id' => 'si_owner', 'status' => 'awaiting_payment', 'submitted_at' => now(), 'amount_due_cents' => 500, 'quoted_total_cents' => 500]);
        $invoice = $this->invoice($old, $target, 'void');
        if ($case === 'nonzero paid') {
            $invoice['amount_paid'] = 1;
        }
        $remote = $this->remote($case === 'wrong plan' ? $target : $old, $invoice, $case === 'still pending');
        if ($case === 'wrong owner') {
            $invoice['customer'] = 'cus_foreign';
            $remote['latest_invoice'] = $invoice;
        }
        Http::fake(['*/subscriptions/sub_owner*' => Http::response($remote)]);
        $response = $this->actingAs($owner)->postJson('/api/v1/billing/plan-changes/'.$change->id.'/refresh');
        $response->assertStatus(match ($case) {
            'wrong plan' => 422, 'wrong owner' => 502, default => 200
        });
        $this->assertSame('awaiting_payment', $change->fresh()->status);
        $this->assertSame($old->id, $subscription->fresh()->billing_plan_id);
        $this->assertDatabaseCount('billing_receipts', 0);
    }

    public static function unprovenVoidedChanges(): array
    {
        return [['nonzero paid'], ['still pending'], ['wrong plan'], ['wrong owner']];
    }
}
