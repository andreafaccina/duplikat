<?php

namespace Tests\Feature;

use App\Models\BillingPlan;
use App\Models\BillingSubscription;
use App\Models\BillingUsagePeriod;
use App\Models\OperationalAlert;
use App\Models\User;
use App\Notifications\OperationalAlertNotification;
use App\Services\OperationalAlertDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class QuotaAlertDeliveryTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('quotaMessages')]
    public function test_a_current_quota_alert_is_queued_once_and_renders_the_correct_description_to_memory(int $occupied, string $code, string $description): void
    {
        [$owner, , $alert] = $this->scenario($occupied, $code);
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
    }

    public static function quotaMessages(): array
    {
        return [
            'near_limit' => [48, 'billing_quota_near_limit', 'La quota mensile di aperture copiate è vicina al limite.'],
            'exhausted' => [60, 'billing_quota_exhausted', 'chiusure e protezioni delle posizioni esistenti restano consentite.'],
        ];
    }

    public function test_a_quota_alert_that_is_already_obsolete_is_not_queued(): void
    {
        [$owner, $period, $alert] = $this->scenario();
        $period->update(['reserved_count' => 47]);

        app(OperationalAlertDelivery::class)->enqueue($alert);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertNull($alert->fresh()->email_queued_at);
        $this->assertFalse((new OperationalAlertNotification($alert->id, 1))->shouldSend($owner, 'mail'));
        $this->assertSame('active', $alert->fresh()->status);
    }

    #[DataProvider('staleQuotaChanges')]
    public function test_the_worker_rechecks_current_quota_before_delivering_an_already_queued_alert(string $change, int $occupied, string $code): void
    {
        [$owner, $period, $alert] = $this->scenario($occupied, $code);
        app(OperationalAlertDelivery::class)->enqueue($alert);
        $this->assertDatabaseCount('jobs', 1);
        match ($change) {
            'release' => $period->update(['reserved_count' => 47]),
            'deescalation' => $period->update(['reserved_count' => 59]),
            'escalation' => $period->update(['reserved_count' => 60]),
            'upgrade' => $this->subscribe($owner, 500),
            'unlimited' => $this->subscribe($owner, null),
            'month_rollover' => $this->nextMonthWithExhaustedQuota($owner),
        };

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'notifications', '--once' => true])->assertSuccessful();

        $this->assertCount(0, Mail::mailer('smtp')->getSymfonyTransport()->messages());
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame('active', $alert->fresh()->status);
        $this->assertFalse((new OperationalAlertNotification($alert->id, 1))->shouldSend($owner, 'mail'));
    }

    public static function staleQuotaChanges(): array
    {
        return [
            'reservation_released' => ['release', 60, 'billing_quota_exhausted'],
            'only_warning_now' => ['deescalation', 60, 'billing_quota_exhausted'],
            'warning_has_escalated' => ['escalation', 48, 'billing_quota_near_limit'],
            'larger_plan_purchased' => ['upgrade', 60, 'billing_quota_exhausted'],
            'unlimited_plan_purchased' => ['unlimited', 60, 'billing_quota_exhausted'],
            'new_month_also_exhausted' => ['month_rollover', 60, 'billing_quota_exhausted'],
        ];
    }

    /** @return array{User, BillingUsagePeriod, OperationalAlert} */
    private function scenario(int $occupied = 60, string $code = 'billing_quota_exhausted'): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31T23:59:30Z'));
        config(['alerts.email_enabled' => true, 'mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'array'], 'app.url' => 'https://duplikat.example']);
        $owner = User::factory()->create(['operational_email_enabled' => true, 'operational_email_min_severity' => 'warning']);
        $period = BillingUsagePeriod::factory()->create(['user_id' => $owner->id, 'reserved_count' => $occupied]);
        $alert = OperationalAlert::factory()->create(['user_id' => $owner->id, 'fingerprint' => 'billing:2026-12-01:'.$code,
            'code' => $code, 'source' => 'billing', 'severity' => $code === 'billing_quota_exhausted' ? 'critical' : 'warning']);

        return [$owner, $period, $alert];
    }

    private function subscribe(User $owner, ?int $limit): void
    {
        $plan = BillingPlan::factory()->create(['monthly_trade_limit' => $limit]);
        BillingSubscription::factory()->create(['user_id' => $owner->id, 'billing_plan_id' => $plan->id]);
    }

    private function nextMonthWithExhaustedQuota(User $owner): void
    {
        BillingUsagePeriod::factory()->create(['user_id' => $owner->id, 'period_start' => '2027-01-01', 'reserved_count' => 60]);
        $this->travel(1)->minutes();
    }
}
