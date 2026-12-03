<?php

namespace Tests\Feature;

use App\Models\BillingPlan;
use App\Models\BillingSubscription;
use App\Models\CopyRule;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\Billing\Entitlements;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BillingEntitlementsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{User, CopyRule} */
    private function scenario(): array
    {
        $owner = User::factory()->create();
        $master = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Master', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'master']);
        $follower = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Follower', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'follower']);
        $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'multiplier_bps' => 10000, 'symbols' => ['EURUSD']]);

        return [$owner, $rule];
    }

    private function locked(User $owner, \Closure $action): mixed
    {
        return DB::transaction(function () use ($owner, $action): mixed {
            User::whereKey($owner->id)->lockForUpdate()->firstOrFail();

            return $action(app(Entitlements::class));
        });
    }

    public function test_free_plan_is_the_only_seeded_plan_and_applies_without_payment(): void
    {
        [$owner] = $this->scenario();
        $summary = app(Entitlements::class)->summary($owner->id);

        $this->assertDatabaseCount('billing_plans', 1);
        $this->assertSame('free', $summary['plan']['code']);
        $this->assertSame(1, $summary['max_copy_pairs']);
        $this->assertSame(60, $summary['monthly_trade_limit']);
        $this->assertSame(60, $summary['remaining']);
        $this->assertSame('free', $summary['subscription_status']);
    }

    public function test_a_reservation_is_idempotent_and_consumed_openings_are_not_refunded(): void
    {
        [$owner, $rule] = $this->scenario();
        $this->locked($owner, function (Entitlements $entitlements) use ($owner, $rule): void {
            $this->assertNull($entitlements->reserve($owner->id, $rule->id, 'paper:execution:1'));
            $this->assertNull($entitlements->reserve($owner->id, $rule->id, 'paper:execution:1'));
            $this->assertSame(1, $entitlements->summary($owner->id)['reserved']);
            $entitlements->consume($owner->id, 'paper:execution:1');
            $entitlements->consume($owner->id, 'paper:execution:1');
            $entitlements->release($owner->id, 'paper:execution:1');
        });

        $this->assertDatabaseCount('billing_usages', 1);
        $this->assertDatabaseHas('billing_usages', ['reference' => 'paper:execution:1', 'status' => 'consumed']);
        $this->assertSame(1, app(Entitlements::class)->summary($owner->id)['used']);
        $this->assertSame(0, app(Entitlements::class)->summary($owner->id)['reserved']);
        $this->assertSame(59, app(Entitlements::class)->summary($owner->id)['remaining']);
    }

    public function test_sixtieth_opening_is_allowed_and_sixty_first_is_blocked_including_unknown_reservations(): void
    {
        [$owner, $rule] = $this->scenario();
        $this->locked($owner, function (Entitlements $entitlements) use ($owner, $rule): void {
            for ($number = 1; $number <= 60; $number++) {
                $this->assertNull($entitlements->reserve($owner->id, $rule->id, 'terminal:copy:'.$number.':open'));
                if ($number < 60) {
                    $entitlements->consume($owner->id, 'terminal:copy:'.$number.':open');
                }
            }
            $this->assertSame('billing_trade_limit', $entitlements->reserve($owner->id, $rule->id, 'terminal:copy:61:open'));
            $this->assertSame(59, $entitlements->summary($owner->id)['used']);
            $this->assertSame(1, $entitlements->summary($owner->id)['reserved']);
            $this->assertSame(0, $entitlements->summary($owner->id)['remaining']);
        });
    }

    public function test_known_refusal_releases_capacity_and_duplicate_release_does_not_underflow(): void
    {
        [$owner, $rule] = $this->scenario();
        BillingPlan::where('code', 'free')->update(['monthly_trade_limit' => 1]);
        $this->locked($owner, function (Entitlements $entitlements) use ($owner, $rule): void {
            $this->assertNull($entitlements->reserve($owner->id, $rule->id, 'ctrader:copy:1:open'));
            $this->assertSame('billing_trade_limit', $entitlements->reserve($owner->id, $rule->id, 'ctrader:copy:2:open'));
            $entitlements->release($owner->id, 'ctrader:copy:1:open');
            $entitlements->release($owner->id, 'ctrader:copy:1:open');
            $this->assertNull($entitlements->reserve($owner->id, $rule->id, 'ctrader:copy:2:open'));
            $this->assertSame(1, $entitlements->summary($owner->id)['reserved']);
        });
    }

    public function test_late_confirmation_counts_in_original_utc_month_and_new_month_starts_empty(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 23:59:59', 'UTC'));
        [$owner, $rule] = $this->scenario();
        $this->locked($owner, fn (Entitlements $e): ?string => $e->reserve($owner->id, $rule->id, 'ctrader:copy:1:open'));
        $this->travelTo(CarbonImmutable::parse('2027-01-01 00:00:01', 'UTC'));
        $this->locked($owner, fn (Entitlements $e) => $e->consume($owner->id, 'ctrader:copy:1:open'));

        $this->assertDatabaseHas('billing_usage_periods', ['user_id' => $owner->id, 'period_start' => '2026-12-01', 'reserved_count' => 0, 'consumed_count' => 1]);
        $this->assertSame('2027-01-01', app(Entitlements::class)->summary($owner->id)['period_start']);
        $this->assertSame(0, app(Entitlements::class)->summary($owner->id)['used']);
        $this->assertSame(60, app(Entitlements::class)->summary($owner->id)['remaining']);
    }

    public function test_paid_access_requires_active_status_and_a_future_paid_until(): void
    {
        $this->freezeTime();
        [$owner] = $this->scenario();
        $plan = BillingPlan::factory()->create(['max_copy_pairs' => 7, 'monthly_trade_limit' => 900]);
        $subscription = BillingSubscription::factory()->create(['user_id' => $owner->id, 'billing_plan_id' => $plan->id]);

        $this->assertSame(7, app(Entitlements::class)->limits($owner->id)['max_copy_pairs']);
        $subscription->update(['status' => 'past_due']);
        $this->assertSame('free', app(Entitlements::class)->limits($owner->id)['plan']['code']);
        $subscription->update(['status' => 'active', 'paid_until' => now()]);
        $this->assertSame('free', app(Entitlements::class)->limits($owner->id)['plan']['code']);
        $subscription->update(['paid_until' => null]);
        $this->assertSame('free', app(Entitlements::class)->limits($owner->id)['plan']['code']);
    }

    public function test_plan_edits_and_deactivation_do_not_change_a_paid_subscription_snapshot(): void
    {
        [$owner] = $this->scenario();
        $plan = BillingPlan::factory()->create(['max_copy_pairs' => 8, 'monthly_trade_limit' => 400]);
        BillingSubscription::factory()->create(['user_id' => $owner->id, 'billing_plan_id' => $plan->id]);
        $plan->update(['max_copy_pairs' => 2, 'monthly_trade_limit' => 25, 'active' => false]);

        $this->assertSame(8, app(Entitlements::class)->limits($owner->id)['max_copy_pairs']);
        $this->assertSame(400, app(Entitlements::class)->limits($owner->id)['monthly_trade_limit']);
    }

    public function test_downgrade_allows_only_the_oldest_enabled_pairs_for_new_openings(): void
    {
        $this->freezeTime();
        [$owner, $first] = $this->scenario();
        $follower = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Second follower', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'second']);
        $second = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $first->master_account_id, 'follower_account_id' => $follower->id, 'multiplier_bps' => 10000, 'symbols' => ['EURUSD']]);
        $plan = BillingPlan::factory()->create(['max_copy_pairs' => 2]);
        $subscription = BillingSubscription::factory()->create(['user_id' => $owner->id, 'billing_plan_id' => $plan->id]);
        $entitlements = app(Entitlements::class);
        $this->assertTrue($entitlements->ruleAllowed($owner->id, $second->id));
        $subscription->update(['paid_until' => now()]);

        $this->assertTrue($entitlements->ruleAllowed($owner->id, $first->id));
        $this->assertFalse($entitlements->ruleAllowed($owner->id, $second->id));
        $this->assertFalse($entitlements->canEnableRule($owner->id));
        $this->assertSame([$first->id], $entitlements->summary($owner->id)['allowed_rule_ids']);
        $this->assertSame('billing_pair_limit', $this->locked($owner, fn (Entitlements $e): ?string => $e->reserve($owner->id, $second->id, 'paper:execution:3')));
        $first->update(['enabled' => false]);
        $this->assertTrue($entitlements->ruleAllowed($owner->id, $second->id));
    }

    public function test_unlimited_monthly_plan_still_tracks_consumption(): void
    {
        [$owner, $rule] = $this->scenario();
        $plan = BillingPlan::factory()->create(['monthly_trade_limit' => null]);
        BillingSubscription::factory()->create(['user_id' => $owner->id, 'billing_plan_id' => $plan->id]);
        $this->locked($owner, function (Entitlements $e) use ($owner, $rule): void {
            $this->assertNull($e->reserve($owner->id, $rule->id, 'paper:execution:1'));
            $e->consume($owner->id, 'paper:execution:1');
        });

        $summary = app(Entitlements::class)->summary($owner->id);
        $this->assertNull($summary['remaining']);
        $this->assertSame(1, $summary['used']);
    }

    public function test_usage_and_paid_access_are_isolated_between_workspaces(): void
    {
        [$firstOwner, $firstRule] = $this->scenario();
        [$secondOwner, $secondRule] = $this->scenario();
        $plan = BillingPlan::factory()->create();
        BillingSubscription::factory()->create(['user_id' => $firstOwner->id, 'billing_plan_id' => $plan->id]);
        $this->locked($firstOwner, fn (Entitlements $e): ?string => $e->reserve($firstOwner->id, $firstRule->id, 'paper:execution:1'));
        $this->locked($secondOwner, fn (Entitlements $e): ?string => $e->reserve($secondOwner->id, $secondRule->id, 'paper:execution:1'));
        $this->locked($secondOwner, fn (Entitlements $e) => $e->release($secondOwner->id, 'paper:execution:1'));

        $this->assertSame(1, app(Entitlements::class)->summary($firstOwner->id)['reserved']);
        $this->assertSame(0, app(Entitlements::class)->summary($secondOwner->id)['reserved']);
        $this->assertSame('free', app(Entitlements::class)->limits($secondOwner->id)['plan']['code']);
        $this->assertDatabaseCount('billing_usages', 2);
    }

    public function test_failed_business_transaction_does_not_leak_usage_reservations(): void
    {
        [$owner, $rule] = $this->scenario();
        try {
            $this->locked($owner, function (Entitlements $e) use ($owner, $rule): void {
                $e->reserve($owner->id, $rule->id, 'paper:execution:1');
                throw new \RuntimeException('Simulated failure');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated failure', $exception->getMessage());
        }

        $this->assertDatabaseCount('billing_usages', 0);
        $this->assertDatabaseCount('billing_usage_periods', 0);
    }
}
