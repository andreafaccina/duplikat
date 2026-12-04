<?php

namespace Tests\Feature;

use App\Models\BillingUsagePeriod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BillingQuotaMonitoringTest extends TestCase
{
    use RefreshDatabase;

    public function test_monitoring_exposes_only_the_owners_quota_without_creating_usage_or_alerts(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        Http::fake();
        $owner = User::factory()->unverified()->create();
        $foreign = BillingUsagePeriod::factory()->create(['consumed_count' => 60]);

        $response = $this->actingAs($owner)->getJson('/api/v1/monitoring?user_id='.$foreign->user_id)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame([
            'period_start' => '2026-12-01', 'period_end' => '2027-01-01', 'timezone' => 'UTC',
            'monthly_trade_limit' => 60, 'used' => 0, 'reserved' => 0, 'remaining' => 60,
            'warning_percent' => 80, 'warning_at' => 48, 'state' => 'available',
        ], $response->json('billing_quota'));
        $response->assertJsonPath('summary.status', 'idle')->assertJsonPath('issues', []);
        $this->assertDatabaseCount('billing_usage_periods', 1);
        $this->assertDatabaseCount('operational_alerts', 0);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
    }

    public function test_a_near_limit_issue_counts_one_condition_and_preserves_usage_on_read(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $period = BillingUsagePeriod::factory()->create(['consumed_count' => 44, 'reserved_count' => 4]);
        $before = $period->fresh()->getRawOriginal();

        $response = $this->actingAs(User::findOrFail($period->user_id))->getJson('/api/v1/monitoring')->assertOk();

        $response->assertJsonPath('billing_quota.used', 44)->assertJsonPath('billing_quota.reserved', 4)
            ->assertJsonPath('billing_quota.remaining', 12)->assertJsonPath('billing_quota.state', 'near_limit')
            ->assertJsonPath('summary.status', 'attention')->assertJsonPath('summary.issues_total', 1)
            ->assertJsonPath('summary.connections_total', 0)->assertJsonPath('summary.uncertain_commands', 0);
        $this->assertSame([[
            'key' => 'billing:2026-12-01:billing_quota_near_limit', 'code' => 'billing_quota_near_limit',
            'source' => 'billing', 'entity_id' => null, 'severity' => 'warning', 'count' => 1,
        ]], $response->json('issues'));
        $this->assertSame($before, $period->fresh()->getRawOriginal());
        $this->assertDatabaseCount('operational_alerts', 0);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public function test_exhausted_quota_is_critical_without_also_reporting_a_near_limit_warning(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $period = BillingUsagePeriod::factory()->create(['consumed_count' => 55, 'reserved_count' => 5]);

        $response = $this->actingAs(User::findOrFail($period->user_id))->getJson('/api/v1/monitoring')->assertOk();

        $response->assertJsonPath('billing_quota.state', 'exhausted')->assertJsonPath('billing_quota.remaining', 0)
            ->assertJsonPath('summary.issues_total', 1)->assertJsonCount(1, 'issues')
            ->assertJsonPath('issues.0.code', 'billing_quota_exhausted')->assertJsonPath('issues.0.severity', 'critical');
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_new_utc_month_uses_its_own_counters_even_when_the_local_date_is_still_december(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31T16:00:00-08:00'));
        $period = BillingUsagePeriod::factory()->create(['period_start' => '2026-12-01', 'consumed_count' => 60]);

        $this->actingAs(User::findOrFail($period->user_id))->getJson('/api/v1/monitoring')->assertOk()
            ->assertJsonPath('billing_quota.period_start', '2027-01-01')->assertJsonPath('billing_quota.period_end', '2027-02-01')
            ->assertJsonPath('billing_quota.used', 0)->assertJsonPath('billing_quota.reserved', 0)
            ->assertJsonPath('billing_quota.state', 'available')->assertJsonPath('issues', []);
        $this->assertDatabaseCount('billing_usage_periods', 1);
    }
}
