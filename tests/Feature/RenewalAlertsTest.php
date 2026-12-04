<?php

namespace Tests\Feature;

use App\Models\BillingMandate;
use App\Models\BillingRenewal;
use App\Models\BillingSubscription;
use App\Models\OperationalAlert;
use App\Models\User;
use App\Services\Billing\RenewalAlerts;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RenewalAlertsTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_subscription_returns_no_renewal_condition_without_writing_or_calling_providers(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        Http::preventStrayRequests();
        $owner = User::factory()->create();

        $result = app(RenewalAlerts::class)->forUser($owner->id);

        $this->assertSame(['renewal' => ['state' => 'none', 'provider' => null, 'paid_until' => null], 'issue' => null], $result);
        $this->assertDatabaseCount('billing_subscriptions', 0);
        $this->assertDatabaseCount('operational_alerts', 0);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
    }

    #[DataProvider('subscriptionStates')]
    public function test_only_current_explicit_paid_subscription_problems_produce_a_condition(string $provider, string $status, ?string $providerStatus, bool $cancelled, bool $paid, string $state, ?string $code): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $subscription = BillingSubscription::factory()->create(['provider' => $provider, 'status' => $status, 'provider_status' => $providerStatus,
            'cancel_at_period_end' => $cancelled, 'paid_until' => $paid ? '2026-12-01 10:00:00' : null]);
        $before = $subscription->fresh()->getRawOriginal();

        $result = app(RenewalAlerts::class)->forUser($subscription->user_id);

        $this->assertSame($state, $result['renewal']['state']);
        $this->assertSame($code, $result['issue']['code'] ?? null);
        if ($code !== null) {
            $this->assertSame(['key' => 'billing:subscription:'.$subscription->id.':1796119200:'.$code, 'code' => $code,
                'source' => 'billing', 'entity_id' => null, 'severity' => 'critical', 'count' => 1], $result['issue']);
            $this->assertSame(['state' => $state, 'provider' => $provider, 'paid_until' => '2026-12-01T10:00:00+00:00'], $result['renewal']);
        }
        $this->assertSame($before, $subscription->fresh()->getRawOriginal());
    }

    public static function subscriptionStates(): array
    {
        return [
            'stripe_past_due' => ['stripe', 'past_due', 'past_due', false, true, 'attention', 'billing_renewal_attention'],
            'stripe_unpaid' => ['stripe', 'unpaid', 'unpaid', false, true, 'attention', 'billing_renewal_attention'],
            'stripe_paused' => ['stripe', 'paused', 'paused', false, true, 'attention', 'billing_renewal_attention'],
            'paypal_suspended' => ['paypal', 'past_due', 'SUSPENDED', false, true, 'attention', 'billing_renewal_attention'],
            'axerve_failed' => ['bancasella', 'past_due', 'PAYMENT_FAILED', false, true, 'attention', 'billing_renewal_attention'],
            'axerve_billing_gap' => ['bancasella', 'past_due', 'BILLING_GAP_REVIEW', false, true, 'attention', 'billing_renewal_attention'],
            'axerve_expired_authorization' => ['bancasella', 'canceled', 'EXPIRED', true, true, 'authorization_required', 'billing_renewal_authorization_required'],
            'unpaid_initial_checkout' => ['stripe', 'past_due', 'past_due', false, false, 'none', null],
            'incomplete_checkout' => ['paypal', 'incomplete', 'APPROVED', false, false, 'none', null],
            'canceled_subscription' => ['stripe', 'canceled', 'canceled', false, true, 'none', null],
            'expired_incomplete' => ['stripe', 'incomplete_expired', 'incomplete_expired', false, true, 'none', null],
            'voluntary_disablement' => ['stripe', 'past_due', 'past_due', true, true, 'ok', null],
            'provider_cancelled' => ['paypal', 'past_due', 'CANCELLED', false, true, 'ok', null],
            'active_coverage_expired_alone_is_not_payment_failure' => ['paypal', 'active', 'ACTIVE', false, true, 'ok', null],
            'unknown_provider' => ['other', 'past_due', 'past_due', false, true, 'none', null],
        ];
    }

    #[DataProvider('uncertainStates')]
    public function test_uncertain_renewals_require_owned_paid_parents_due_date_and_the_submission_grace(string $status, int $age, bool $futureDue, bool $expected): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $renewal = BillingRenewal::factory()->create(['status' => $status, 'created_at' => now()->subSeconds($age),
            'due_at' => $futureDue ? now()->addSecond() : now()]);

        $result = app(RenewalAlerts::class)->forUser($renewal->user_id);

        $this->assertSame($expected ? 'uncertain' : 'ok', $result['renewal']['state']);
        $this->assertSame($expected ? ['key' => 'billing:renewal:'.$renewal->id.':billing_renewal_uncertain', 'code' => 'billing_renewal_uncertain',
            'source' => 'billing', 'entity_id' => null, 'severity' => 'critical', 'count' => 1] : null, $result['issue']);
    }

    public static function uncertainStates(): array
    {
        return [
            'unknown_is_immediate' => ['unknown', 0, false, true],
            'submission_still_fresh' => ['submitting', 59, false, false],
            'exact_60_seconds_is_not_stale' => ['submitting', 60, false, false],
            'submission_over_60_seconds' => ['submitting', 61, false, true],
            'future_due_is_not_current' => ['unknown', 90, true, false],
            'paid_is_terminal' => ['paid', 90, false, false],
            'known_failure_is_not_uncertain' => ['failed', 90, false, false],
            'cancelled_is_terminal' => ['cancelled', 90, false, false],
        ];
    }

    public function test_unresolved_older_renewal_takes_precedence_after_cancellation_and_a_newer_subscription(): void
    {
        $this->freezeTime();
        $renewal = BillingRenewal::factory()->create(['status' => 'unknown']);
        BillingSubscription::whereKey($renewal->billing_subscription_id)->update(['status' => 'canceled', 'provider_status' => 'CANCELLED', 'cancel_at_period_end' => true]);
        BillingMandate::whereKey($renewal->billing_mandate_id)->update(['status' => 'cancelled']);
        BillingSubscription::factory()->create(['user_id' => $renewal->user_id]);

        $result = app(RenewalAlerts::class)->forUser($renewal->user_id);

        $this->assertSame('uncertain', $result['renewal']['state']);
        $this->assertSame('billing:renewal:'.$renewal->id.':billing_renewal_uncertain', $result['issue']['key']);
        $this->assertSame('bancasella', $result['renewal']['provider']);
    }

    public function test_new_subscription_suppresses_historical_problems_and_no_expiration_is_inferred_from_mandate_dates(): void
    {
        $this->freezeTime();
        $mandate = BillingMandate::factory()->create(['status' => 'expired', 'agreement_expires_at' => now()->subDay()]);
        $subscription = BillingSubscription::findOrFail($mandate->billing_subscription_id);
        $subscription->update(['status' => 'canceled', 'provider_status' => 'EXPIRED']);
        $new = BillingSubscription::factory()->create(['user_id' => $subscription->user_id]);

        $service = app(RenewalAlerts::class);
        $this->assertSame('ok', $service->forUser($subscription->user_id)['renewal']['state']);

        $new->update(['provider' => 'bancasella', 'provider_status' => 'ACTIVE']);
        BillingMandate::factory()->create(['billing_subscription_id' => $new->id, 'user_id' => $new->user_id,
            'status' => 'expired', 'agreement_expires_at' => now()->subDay()]);
        $this->assertNull($service->forUser($new->user_id)['issue']);
    }

    #[DataProvider('inconsistentRenewals')]
    public function test_uncertain_renewal_does_not_read_another_owners_or_inconsistent_parent(string $change): void
    {
        $this->freezeTime();
        $renewal = BillingRenewal::factory()->create(['status' => 'unknown']);
        $owner = $renewal->user_id;
        $foreign = User::factory()->create();
        match ($change) {
            'renewal_owner' => $renewal->update(['user_id' => $foreign->id]),
            'subscription_owner' => BillingSubscription::whereKey($renewal->billing_subscription_id)->update(['user_id' => $foreign->id]),
            'mandate_owner' => BillingMandate::whereKey($renewal->billing_mandate_id)->update(['user_id' => $foreign->id]),
            'different_mandate_subscription' => BillingMandate::whereKey($renewal->billing_mandate_id)->update(['billing_subscription_id' => BillingSubscription::factory()->create(['user_id' => $owner])->id]),
            'not_axerve' => BillingSubscription::whereKey($renewal->billing_subscription_id)->update(['provider' => 'stripe']),
            'no_prior_payment' => BillingSubscription::whereKey($renewal->billing_subscription_id)->update(['paid_until' => null]),
        };

        $this->assertNull(app(RenewalAlerts::class)->forUser($owner)['issue']);
    }

    public static function inconsistentRenewals(): array
    {
        return [
            'renewal_owner' => ['renewal_owner'], 'subscription_owner' => ['subscription_owner'],
            'mandate_owner' => ['mandate_owner'], 'different_mandate_subscription' => ['different_mandate_subscription'],
            'not_axerve' => ['not_axerve'], 'no_prior_payment' => ['no_prior_payment'],
        ];
    }

    public function test_matching_requires_current_key_code_source_and_severity(): void
    {
        $this->freezeTime();
        $subscription = BillingSubscription::factory()->create(['status' => 'past_due']);
        $service = app(RenewalAlerts::class);
        $issue = $service->forUser($subscription->user_id)['issue'];
        $alert = OperationalAlert::factory()->create(['user_id' => $subscription->user_id, 'fingerprint' => $issue['key'], 'code' => $issue['code'], 'source' => 'billing', 'severity' => 'critical']);

        $this->assertTrue($service->matches($alert));

        foreach (['fingerprint' => 'old-key', 'code' => 'billing_quota_exhausted', 'source' => 'activity', 'severity' => 'warning'] as $field => $value) {
            $changed = clone $alert;
            $changed->setAttribute($field, $value);
            $this->assertFalse($service->matches($changed));
        }
        $subscription->update(['status' => 'active']);
        $this->assertFalse($service->matches($alert));
    }
}
