<?php

namespace Tests\Feature;

use App\Models\BillingPlan;
use App\Models\BillingSubscription;
use App\Models\BillingUsagePeriod;
use App\Models\OperationalAlert;
use App\Models\User;
use App\Services\Billing\QuotaAlerts;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class QuotaAlertsTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_unused_month_returns_the_public_free_quota_without_creating_data(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $owner = User::factory()->create();

        $result = app(QuotaAlerts::class)->forUser($owner->id);

        $this->assertSame([
            'quota' => ['period_start' => '2026-12-01', 'period_end' => '2027-01-01', 'timezone' => 'UTC',
                'monthly_trade_limit' => 60, 'used' => 0, 'reserved' => 0, 'remaining' => 60,
                'warning_percent' => 80, 'warning_at' => 48, 'state' => 'available'],
            'issue' => null,
        ], $result);
        $this->assertDatabaseCount('billing_usage_periods', 0);
        $this->assertDatabaseCount('operational_alerts', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    #[DataProvider('quotaBoundaries')]
    public function test_quota_state_uses_consumed_and_reserved_openings_at_exact_integer_boundaries(int $limit, int $used, int $reserved, int $warningAt, string $state, ?string $code, ?string $severity, int $remaining): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        BillingPlan::where('code', 'free')->update(['monthly_trade_limit' => $limit]);
        $period = BillingUsagePeriod::factory()->create(['consumed_count' => $used, 'reserved_count' => $reserved]);
        $before = $period->fresh()->getRawOriginal();

        $result = app(QuotaAlerts::class)->forUser($period->user_id);

        $this->assertSame($state, $result['quota']['state']);
        $this->assertSame($warningAt, $result['quota']['warning_at']);
        $this->assertSame($remaining, $result['quota']['remaining']);
        $this->assertSame($code === null ? null : ['key' => 'billing:2026-12-01:'.$code, 'code' => $code,
            'source' => 'billing', 'entity_id' => null, 'severity' => $severity, 'count' => 1], $result['issue']);
        $this->assertSame($before, $period->fresh()->getRawOriginal());
    }

    public static function quotaBoundaries(): array
    {
        return [
            'free_below_warning' => [60, 47, 0, 48, 'available', null, null, 13],
            'free_exact_warning' => [60, 48, 0, 48, 'near_limit', 'billing_quota_near_limit', 'warning', 12],
            'free_last_available_opening' => [60, 59, 0, 48, 'near_limit', 'billing_quota_near_limit', 'warning', 1],
            'free_exact_exhaustion' => [60, 60, 0, 48, 'exhausted', 'billing_quota_exhausted', 'critical', 0],
            'reservation_fills_remaining_capacity' => [60, 59, 1, 48, 'exhausted', 'billing_quota_exhausted', 'critical', 0],
            'only_reservations_reach_warning' => [60, 0, 48, 48, 'near_limit', 'billing_quota_near_limit', 'warning', 12],
            'usage_above_downgraded_limit' => [60, 75, 0, 48, 'exhausted', 'billing_quota_exhausted', 'critical', 0],
            'fractional_warning_is_not_rounded_down' => [51, 40, 0, 41, 'available', null, null, 11],
            'fractional_warning_is_reached' => [51, 41, 0, 41, 'near_limit', 'billing_quota_near_limit', 'warning', 10],
            'single_opening_limit_starts_available' => [1, 0, 0, 1, 'available', null, null, 1],
            'single_opening_limit_goes_directly_to_exhaustion' => [1, 1, 0, 1, 'exhausted', 'billing_quota_exhausted', 'critical', 0],
        ];
    }

    public function test_paid_quota_uses_the_effective_subscription_snapshot_instead_of_the_current_catalog(): void
    {
        $this->freezeTime();
        $plan = BillingPlan::factory()->create(['monthly_trade_limit' => 100]);
        $subscription = BillingSubscription::factory()->create(['billing_plan_id' => $plan->id]);
        BillingUsagePeriod::factory()->create(['user_id' => $subscription->user_id, 'consumed_count' => 80]);
        $plan->update(['monthly_trade_limit' => 1000]);

        $result = app(QuotaAlerts::class)->forUser($subscription->user_id);

        $this->assertSame(100, $result['quota']['monthly_trade_limit']);
        $this->assertSame(80, $result['quota']['warning_at']);
        $this->assertSame('near_limit', $result['quota']['state']);
    }

    public function test_an_effective_unlimited_plan_has_no_warning_even_with_usage_above_free_capacity(): void
    {
        $this->freezeTime();
        $plan = BillingPlan::factory()->create(['monthly_trade_limit' => null]);
        $subscription = BillingSubscription::factory()->create(['billing_plan_id' => $plan->id]);
        BillingUsagePeriod::factory()->create(['user_id' => $subscription->user_id, 'consumed_count' => 9000, 'reserved_count' => 100]);

        $result = app(QuotaAlerts::class)->forUser($subscription->user_id);

        $this->assertSame('unlimited', $result['quota']['state']);
        $this->assertNull($result['quota']['monthly_trade_limit']);
        $this->assertNull($result['quota']['warning_at']);
        $this->assertNull($result['quota']['remaining']);
        $this->assertNull($result['issue']);
    }

    public function test_expired_paid_coverage_falls_back_to_free_without_resetting_current_usage(): void
    {
        $this->freezeTime();
        $subscription = BillingSubscription::factory()->create(['paid_until' => now()]);
        BillingUsagePeriod::factory()->create(['user_id' => $subscription->user_id, 'consumed_count' => 59, 'reserved_count' => 1]);

        $result = app(QuotaAlerts::class)->forUser($subscription->user_id);

        $this->assertSame(60, $result['quota']['monthly_trade_limit']);
        $this->assertSame(59, $result['quota']['used']);
        $this->assertSame(1, $result['quota']['reserved']);
        $this->assertSame('exhausted', $result['quota']['state']);
    }

    public function test_only_the_requested_users_current_utc_month_is_read(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31T23:30:00Z'));
        config(['app.timezone' => 'Europe/Budapest']);
        $owner = User::factory()->create();
        BillingUsagePeriod::factory()->create(['user_id' => $owner->id, 'period_start' => '2026-12-01', 'consumed_count' => 48]);
        BillingUsagePeriod::factory()->create(['user_id' => $owner->id, 'period_start' => '2027-01-01', 'consumed_count' => 60]);
        BillingUsagePeriod::factory()->create(['period_start' => '2026-12-01', 'consumed_count' => 60]);

        $result = app(QuotaAlerts::class)->forUser($owner->id, CarbonImmutable::parse('2027-01-01T00:30:00+01:00'));

        $this->assertSame('2026-12-01', $result['quota']['period_start']);
        $this->assertSame(48, $result['quota']['used']);
        $this->assertSame('billing:2026-12-01:billing_quota_near_limit', $result['issue']['key']);
        $this->travel(1)->hours();
        $next = app(QuotaAlerts::class)->forUser($owner->id);
        $this->assertSame('2027-01-01', $next['quota']['period_start']);
        $this->assertSame(60, $next['quota']['used']);
        $this->assertSame('billing:2027-01-01:billing_quota_exhausted', $next['issue']['key']);
    }

    public function test_matching_requires_the_exact_current_fingerprint_code_severity_and_source(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $period = BillingUsagePeriod::factory()->create(['consumed_count' => 60]);
        $alert = OperationalAlert::factory()->create(['user_id' => $period->user_id,
            'fingerprint' => 'billing:2026-12-01:billing_quota_exhausted', 'code' => 'billing_quota_exhausted', 'source' => 'billing', 'severity' => 'critical']);
        $service = app(QuotaAlerts::class);

        $this->assertTrue($service->matches($alert));

        foreach (['fingerprint' => 'billing:2026-11-01:billing_quota_exhausted', 'code' => 'billing_quota_near_limit', 'severity' => 'warning', 'source' => 'activity'] as $field => $value) {
            $modified = clone $alert;
            $modified->setAttribute($field, $value);
            $this->assertFalse($service->matches($modified));
        }
    }
}
