<?php

namespace Tests\Feature;

use App\Console\Commands\ScanOperationalAlerts;
use App\Models\BillingPlan;
use App\Models\BillingSubscription;
use App\Models\BillingUsagePeriod;
use App\Models\OperationalAlert;
use App\Models\User;
use App\Services\OperationalAlerts;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class BillingQuotaAlertLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_quota_alert_uses_the_existing_grace_and_reading_it_does_not_change_trading(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $period = BillingUsagePeriod::factory()->create(['consumed_count' => 48]);
        $scanner = app(OperationalAlerts::class);

        $this->assertTrue($scanner->scanUser($period->user_id));
        $this->assertDatabaseHas('operational_alerts', ['code' => 'billing_quota_near_limit', 'source' => 'billing', 'status' => 'pending', 'activated_at' => null]);
        $this->travel(119)->seconds();
        $scanner->scanUser($period->user_id);
        $this->assertSame('pending', OperationalAlert::sole()->status);
        $this->travel(1)->seconds();
        $scanner->scanUser($period->user_id);
        $scanner->scanUser($period->user_id);

        $alert = OperationalAlert::sole();
        $this->assertSame('active', $alert->status);
        $this->assertSame(1, $alert->generation);
        $this->actingAs(User::findOrFail($period->user_id))->getJson('/api/v1/alerts')->assertOk()
            ->assertJsonPath('unread_count', 1)->assertJsonPath('data.0.code', 'billing_quota_near_limit')->assertJsonPath('data.0.source', 'billing');
        $this->patchJson('/api/v1/alerts/'.$alert->id.'/read', ['generation' => 1])->assertOk()->assertJsonPath('unread_count', 0);
        $this->assertSame(48, $period->fresh()->consumed_count);
        $this->assertFalse(User::findOrFail($period->user_id)->copy_paused);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_escalation_is_exclusive_and_released_reservations_allow_a_new_warning_generation(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        config(['alerts.grace_seconds' => 0]);
        $period = BillingUsagePeriod::factory()->create(['consumed_count' => 47, 'reserved_count' => 1]);
        $scanner = app(OperationalAlerts::class);
        $scanner->scanUser($period->user_id);
        $warning = OperationalAlert::sole();
        $warning->update(['read_at' => now()]);
        $period->update(['reserved_count' => 13]);

        $scanner->scanUser($period->user_id);

        $this->assertSame('resolved', $warning->fresh()->status);
        $this->assertDatabaseHas('operational_alerts', ['code' => 'billing_quota_exhausted', 'status' => 'active', 'severity' => 'critical']);
        $this->assertSame(1, OperationalAlert::where('status', 'active')->count());
        $period->update(['reserved_count' => 0]);
        $scanner->scanUser($period->user_id);
        $this->assertSame(0, OperationalAlert::where('status', 'active')->count());
        $period->update(['reserved_count' => 1]);
        $scanner->scanUser($period->user_id);

        $this->assertSame('active', $warning->fresh()->status);
        $this->assertSame(2, $warning->fresh()->generation);
        $this->assertNull($warning->fresh()->read_at);
        $this->assertDatabaseCount('operational_alerts', 2);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_a_new_month_gets_a_distinct_alert_and_a_new_grace_even_if_both_months_are_near_limit(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31T23:57:00Z'));
        $period = BillingUsagePeriod::factory()->create(['consumed_count' => 48]);
        $scanner = app(OperationalAlerts::class);
        $scanner->scanUser($period->user_id);
        $this->travel(120)->seconds();
        $scanner->scanUser($period->user_id);
        $december = OperationalAlert::sole();
        $this->travel(1)->minutes();
        BillingUsagePeriod::factory()->create(['user_id' => $period->user_id, 'period_start' => '2027-01-01', 'consumed_count' => 48]);

        $scanner->scanUser($period->user_id);

        $this->assertSame('resolved', $december->fresh()->status);
        $january = OperationalAlert::where('fingerprint', 'billing:2027-01-01:billing_quota_near_limit')->sole();
        $this->assertSame('pending', $january->status);
        $this->assertNull($january->activated_at);
        $this->travel(120)->seconds();
        $scanner->scanUser($period->user_id);
        $this->assertSame('active', $january->fresh()->status);
        $this->assertDatabaseCount('operational_alerts', 2);
    }

    public function test_upgrade_resolves_quota_alerts_without_modifying_other_tenants_or_usage(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        config(['alerts.grace_seconds' => 0]);
        $period = BillingUsagePeriod::factory()->create(['consumed_count' => 60]);
        $foreign = OperationalAlert::factory()->create(['source' => 'billing', 'code' => 'billing_quota_exhausted']);
        $before = $foreign->fresh()->getRawOriginal();
        $scanner = app(OperationalAlerts::class);
        $scanner->scanUser($period->user_id);
        $plan = BillingPlan::factory()->create(['monthly_trade_limit' => 100]);
        BillingSubscription::factory()->create(['user_id' => $period->user_id, 'billing_plan_id' => $plan->id]);

        $scanner->scanUser($period->user_id);

        $this->assertDatabaseHas('operational_alerts', ['user_id' => $period->user_id, 'code' => 'billing_quota_exhausted', 'status' => 'resolved']);
        $this->assertSame($before, $foreign->fresh()->getRawOriginal());
        $this->assertSame(60, $period->fresh()->consumed_count);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_scanner_selects_current_nonempty_usage_without_requiring_a_terminal_or_failed_job(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        config(['alerts.grace_seconds' => 0]);
        $previousMonth = BillingUsagePeriod::factory()->create(['period_start' => '2026-11-01', 'consumed_count' => 60]);
        $empty = BillingUsagePeriod::factory()->create();
        $consumed = BillingUsagePeriod::factory()->create(['consumed_count' => 48]);
        $reserved = BillingUsagePeriod::factory()->create(['reserved_count' => 48]);
        $inactive = User::factory()->create();

        $this->artisan('alerts:scan', ['--limit' => 1])->assertSuccessful();

        $this->assertSame($consumed->user_id, Cache::get(ScanOperationalAlerts::CursorKey));
        $this->assertDatabaseCount('operational_alerts', 1);
        $this->artisan('alerts:scan', ['--limit' => 1])->assertSuccessful();
        $this->assertSame($reserved->user_id, Cache::get(ScanOperationalAlerts::CursorKey));
        $this->assertDatabaseCount('operational_alerts', 2);
        foreach ([$previousMonth->user_id, $empty->user_id, $inactive->id] as $userId) {
            $this->assertDatabaseMissing('operational_alerts', ['user_id' => $userId]);
        }
        $this->assertDatabaseCount('terminal_links', 0);
        $this->assertDatabaseCount('ctrader_connections', 0);
        $this->assertDatabaseCount('jobs', 0);
    }
}
