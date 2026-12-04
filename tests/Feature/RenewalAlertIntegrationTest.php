<?php

namespace Tests\Feature;

use App\Console\Commands\ScanOperationalAlerts;
use App\Models\BillingRenewal;
use App\Models\BillingSubscription;
use App\Models\OperationalAlert;
use App\Models\User;
use App\Services\OperationalAlerts;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RenewalAlertIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_monitoring_and_billing_share_public_renewal_state_without_remote_calls_or_changes(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        Http::fake();
        $owner = User::factory()->unverified()->create();
        $subscription = BillingSubscription::factory()->create(['user_id' => $owner->id, 'status' => 'past_due', 'provider_status' => 'PRIVATE_PROVIDER_STATUS',
            'stripe_customer_id' => 'cus_PRIVATE_CUSTOMER', 'paid_until' => CarbonImmutable::parse('2026-12-10T00:00:00Z')]);
        $before = $subscription->fresh()->getRawOriginal();
        $this->actingAs($owner);

        $monitoring = $this->getJson('/api/v1/monitoring')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $billing = $this->getJson('/api/v1/billing')->assertOk();

        $expected = ['state' => 'attention', 'provider' => 'stripe', 'paid_until' => '2026-12-10T00:00:00+00:00'];
        $this->assertSame($expected, $monitoring->json('billing_renewal'));
        $this->assertSame($expected, $billing->json('renewal'));
        $monitoring->assertJsonPath('summary.status', 'attention')->assertJsonPath('summary.issues_total', 1)
            ->assertJsonPath('issues.0.code', 'billing_renewal_attention')->assertJsonPath('issues.0.source', 'billing')
            ->assertJsonPath('issues.0.entity_id', null)->assertJsonPath('issues.0.count', 1);
        $this->assertStringNotContainsString('PRIVATE_PROVIDER_STATUS', $monitoring->getContent());
        $this->assertStringNotContainsString('PRIVATE_CUSTOMER', $monitoring->getContent());
        $this->assertSame($before, $subscription->fresh()->getRawOriginal());
        $this->assertDatabaseCount('operational_alerts', 0);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
    }

    public function test_another_users_subscription_cannot_be_selected_with_query_parameters(): void
    {
        $this->freezeTime();
        $foreign = BillingSubscription::factory()->create(['status' => 'unpaid']);
        $this->actingAs(User::factory()->create());

        $response = $this->getJson('/api/v1/monitoring?user_id='.$foreign->user_id)->assertOk();

        $this->assertSame(['state' => 'none', 'provider' => null, 'paid_until' => null], $response->json('billing_renewal'));
        $response->assertJsonPath('summary.status', 'idle')->assertJsonPath('issues', []);
    }

    public function test_persistent_uncertain_charge_survives_cancellation_until_the_outcome_is_known(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $renewal = BillingRenewal::factory()->create(['status' => 'unknown']);
        $subscription = BillingSubscription::findOrFail($renewal->billing_subscription_id);
        $subscription->update(['status' => 'canceled', 'provider_status' => 'CANCELLED', 'cancel_at_period_end' => true]);
        $scanner = app(OperationalAlerts::class);

        $scanner->scanUser($renewal->user_id);
        $this->travel(119)->seconds();
        $scanner->scanUser($renewal->user_id);
        $this->assertSame('pending', OperationalAlert::sole()->status);
        $this->travel(1)->seconds();
        $scanner->scanUser($renewal->user_id);
        $scanner->scanUser($renewal->user_id);

        $alert = OperationalAlert::sole();
        $this->assertSame('billing_renewal_uncertain', $alert->code);
        $this->assertSame('active', $alert->status);
        $this->assertSame(1, $alert->generation);
        $this->actingAs(User::findOrFail($renewal->user_id))->patchJson('/api/v1/alerts/'.$alert->id.'/read', ['generation' => 1])
            ->assertOk()->assertJsonPath('unread_count', 0);
        $this->assertSame('unknown', $renewal->fresh()->status);
        $renewal->update(['status' => 'paid']);

        $scanner->scanUser($renewal->user_id);

        $this->assertSame('resolved', $alert->fresh()->status);
        $this->assertSame('canceled', $subscription->fresh()->status);
        $this->assertDatabaseCount('operational_alerts', 1);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_a_recovered_subscription_resolves_the_old_problem_and_a_new_paid_period_has_a_new_alert(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        config(['alerts.grace_seconds' => 0]);
        $subscription = BillingSubscription::factory()->create(['status' => 'past_due']);
        $scanner = app(OperationalAlerts::class);
        $scanner->scanUser($subscription->user_id);
        $old = OperationalAlert::sole();
        $old->update(['read_at' => now()]);
        $subscription->update(['status' => 'active', 'paid_until' => now('UTC')->addMonthsNoOverflow(2)]);

        $scanner->scanUser($subscription->user_id);

        $this->assertSame('resolved', $old->fresh()->status);
        $subscription->update(['status' => 'past_due']);
        $scanner->scanUser($subscription->user_id);
        $new = OperationalAlert::where('id', '!=', $old->id)->sole();
        $this->assertSame('active', $new->status);
        $this->assertSame('billing_renewal_attention', $new->code);
        $this->assertNull($new->read_at);
        $this->assertNotSame($old->fingerprint, $new->fingerprint);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_scanner_candidates_include_known_problems_but_skip_old_subscriptions_and_unpaid_checkouts(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        config(['alerts.grace_seconds' => 0]);
        BillingSubscription::factory()->create(['status' => 'past_due', 'paid_until' => null]);
        $historical = BillingSubscription::factory()->create(['status' => 'past_due']);
        BillingSubscription::factory()->create(['user_id' => $historical->user_id, 'status' => 'active']);
        BillingSubscription::factory()->create(['status' => 'active', 'paid_until' => now()->subDay()]);
        BillingSubscription::factory()->create(['status' => 'past_due', 'cancel_at_period_end' => true, 'provider_status' => 'CANCELLED']);
        $attention = BillingSubscription::factory()->create(['status' => 'paused']);
        $expired = BillingSubscription::factory()->create(['provider' => 'bancasella', 'status' => 'canceled', 'provider_status' => 'EXPIRED', 'cancel_at_period_end' => true]);
        $unknown = BillingRenewal::factory()->create(['status' => 'unknown']);

        $this->artisan('alerts:scan', ['--limit' => 1])->assertSuccessful();
        $this->assertSame($attention->user_id, Cache::get(ScanOperationalAlerts::CursorKey));
        $this->artisan('alerts:scan', ['--limit' => 1])->assertSuccessful();
        $this->assertSame($expired->user_id, Cache::get(ScanOperationalAlerts::CursorKey));
        $this->artisan('alerts:scan', ['--limit' => 1])->assertSuccessful();
        $this->assertSame($unknown->user_id, Cache::get(ScanOperationalAlerts::CursorKey));

        $this->assertDatabaseCount('operational_alerts', 3);
        $this->assertDatabaseHas('operational_alerts', ['user_id' => $attention->user_id, 'code' => 'billing_renewal_attention', 'status' => 'active']);
        $this->assertDatabaseHas('operational_alerts', ['user_id' => $expired->user_id, 'code' => 'billing_renewal_authorization_required', 'status' => 'active']);
        $this->assertDatabaseHas('operational_alerts', ['user_id' => $unknown->user_id, 'code' => 'billing_renewal_uncertain', 'status' => 'active']);
        $this->assertDatabaseCount('terminal_links', 0);
        $this->assertDatabaseCount('jobs', 0);
    }
}
