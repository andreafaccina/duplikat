<?php

namespace Tests\Feature;

use App\Models\BillingMandate;
use App\Models\BillingRenewal;
use App\Models\BillingSubscription;
use App\Models\OperationalAlert;
use App\Models\User;
use App\Notifications\OperationalAlertNotification;
use App\Services\Billing\QuotaAlerts;
use App\Services\Billing\RenewalAlerts;
use App\Services\OperationalAlertDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RenewalAlertDeliveryTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('renewalMessages')]
    public function test_current_renewal_alert_is_queued_once_and_delivered_to_memory_with_a_neutral_description(string $code, string $description): void
    {
        [$owner, , , $alert] = $this->scenario($code);
        Http::preventStrayRequests();
        $delivery = app(OperationalAlertDelivery::class);

        $delivery->enqueue($alert);
        $delivery->enqueue($alert);

        $this->assertDatabaseCount('jobs', 1);
        $this->assertNotNull($alert->fresh()->email_queued_at);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'notifications', '--once' => true])->assertSuccessful();
        $messages = Mail::mailer('smtp')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $body = $messages->first()->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString($description, $body);
        $this->assertStringContainsString('https://duplikat.example/?alerts=1', $body);
        $this->assertStringNotContainsString($alert->fingerprint, $body);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertTrue((new OperationalAlertNotification($alert->id, 1))->shouldSend($owner, 'mail'));
        Http::assertNothingSent();
    }

    public static function renewalMessages(): array
    {
        return [
            'subscription_attention' => ['billing_renewal_attention', 'Il rinnovo dell’abbonamento richiede una verifica.'],
            'uncertain_after_cancellation' => ['billing_renewal_uncertain', 'Un rinnovo Banca Sella ha esito incerto.'],
            'authorization_required' => ['billing_renewal_authorization_required', 'L’autorizzazione al rinnovo Banca Sella risulta scaduta.'],
        ];
    }

    #[DataProvider('obsoleteRenewals')]
    public function test_worker_discards_a_queued_renewal_alert_when_its_current_condition_has_changed(string $code, string $change): void
    {
        [$owner, $subscription, $renewal, $alert] = $this->scenario($code);
        app(OperationalAlertDelivery::class)->enqueue($alert);
        $this->assertDatabaseCount('jobs', 1);
        match ($change) {
            'recovered' => $subscription->update(['status' => 'active', 'provider_status' => 'active']),
            'voluntary_cancel' => $subscription->update(['cancel_at_period_end' => true]),
            'new_subscription' => BillingSubscription::factory()->create(['user_id' => $owner->id]),
            'different_paid_period' => $subscription->update(['paid_until' => $subscription->paid_until->addMonth()]),
            'authorization_cancelled' => $subscription->update(['provider_status' => 'CANCELLED']),
            'renewal_paid' => $renewal->update(['status' => 'paid']),
            'renewal_cancelled' => $renewal->update(['status' => 'cancelled']),
            'uncertainty_becomes_attention' => $this->resolveUncertaintyAsFailed($subscription, $renewal),
        };

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'notifications', '--once' => true])->assertSuccessful();

        $this->assertCount(0, Mail::mailer('smtp')->getSymfonyTransport()->messages());
        $this->assertDatabaseCount('jobs', 0);
        $this->assertFalse((new OperationalAlertNotification($alert->id, 1))->shouldSend($owner, 'mail'));
        $this->assertSame('active', $alert->fresh()->status);
    }

    public static function obsoleteRenewals(): array
    {
        return [
            'payment_recovered' => ['billing_renewal_attention', 'recovered'],
            'user_stopped_renewal' => ['billing_renewal_attention', 'voluntary_cancel'],
            'replaced_failed_subscription' => ['billing_renewal_attention', 'new_subscription'],
            'same_problem_in_new_paid_period' => ['billing_renewal_attention', 'different_paid_period'],
            'expired_authorization_replaced' => ['billing_renewal_authorization_required', 'new_subscription'],
            'explicit_expiry_becomes_cancellation' => ['billing_renewal_authorization_required', 'authorization_cancelled'],
            'uncertain_payment_confirmed' => ['billing_renewal_uncertain', 'renewal_paid'],
            'uncertain_attempt_cancelled' => ['billing_renewal_uncertain', 'renewal_cancelled'],
            'uncertain_outcome_resolved_as_failure' => ['billing_renewal_uncertain', 'uncertainty_becomes_attention'],
        ];
    }

    public function test_renewal_delivery_does_not_read_quota_and_unknown_billing_codes_are_not_sent(): void
    {
        [$owner, , , $alert] = $this->scenario('billing_renewal_attention');
        $this->mock(QuotaAlerts::class)->shouldNotReceive('matches');
        $delivery = app(OperationalAlertDelivery::class);

        $delivery->enqueue($alert);

        $this->assertDatabaseCount('jobs', 1);
        $unknown = clone $alert;
        $unknown->code = 'billing_unknown_condition';
        $this->assertFalse($delivery->eligible($owner, $unknown));
    }

    /** @return array{User, BillingSubscription, ?BillingRenewal, OperationalAlert} */
    private function scenario(string $code): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        config(['alerts.email_enabled' => true, 'mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'array'], 'app.url' => 'https://duplikat.example']);
        $owner = User::factory()->create(['operational_email_enabled' => true, 'operational_email_min_severity' => 'critical']);
        $bank = $code !== 'billing_renewal_attention';
        $subscription = BillingSubscription::factory()->create(['user_id' => $owner->id, 'provider' => $bank ? 'bancasella' : 'stripe',
            'status' => $bank ? 'canceled' : 'past_due', 'provider_status' => $bank ? ($code === 'billing_renewal_uncertain' ? 'CANCELLED' : 'EXPIRED') : 'past_due',
            'cancel_at_period_end' => $bank, 'paid_until' => now()->subDay()]);
        $renewal = null;
        if ($code === 'billing_renewal_uncertain') {
            $mandate = BillingMandate::factory()->create(['user_id' => $owner->id, 'billing_subscription_id' => $subscription->id, 'status' => 'cancelled']);
            $renewal = BillingRenewal::factory()->create(['user_id' => $owner->id, 'billing_subscription_id' => $subscription->id,
                'billing_mandate_id' => $mandate->id, 'status' => 'unknown']);
        }
        $issue = app(RenewalAlerts::class)->forUser($owner->id)['issue'];
        $alert = OperationalAlert::factory()->create(['user_id' => $owner->id, 'fingerprint' => $issue['key'], 'code' => $code,
            'source' => 'billing', 'severity' => 'critical']);

        return [$owner, $subscription, $renewal, $alert];
    }

    private function resolveUncertaintyAsFailed(BillingSubscription $subscription, BillingRenewal $renewal): void
    {
        $renewal->update(['status' => 'failed']);
        $subscription->update(['status' => 'past_due', 'provider_status' => 'PAYMENT_FAILED', 'cancel_at_period_end' => false]);
    }
}
