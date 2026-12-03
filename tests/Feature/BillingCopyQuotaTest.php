<?php

namespace Tests\Feature;

use App\Jobs\ProcessCopyExecution;
use App\Models\BillingPlan;
use App\Models\BillingSubscription;
use App\Models\BillingUsage;
use App\Models\BillingUsagePeriod;
use App\Models\CopyExecution;
use App\Models\TradingAccount;
use App\Models\User;
use App\Trading\PaperAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class BillingCopyQuotaTest extends TestCase
{
    use RefreshDatabase;

    private function account(User $owner, string $login): TradingAccount
    {
        return TradingAccount::create(['user_id' => $owner->id, 'name' => $login, 'login' => $login, 'platform' => 'mt5', 'broker' => 'Paper',
            'max_exposure_micros' => 100000000])->refresh();
    }

    private function scenario(): array
    {
        $this->freezeTime();
        Queue::fake([ProcessCopyExecution::class]);
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $master = $this->account($owner, 'master');
        $follower = $this->account($owner, 'follower');
        $rule = $this->postJson('/api/v1/rules', $this->ruleData($master, $follower))->assertCreated()->json();

        return [$owner, $master, $follower, $rule];
    }

    private function ruleData(TradingAccount $master, TradingAccount $follower): array
    {
        return ['master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'multiplier_bps' => 10000, 'symbols' => ['EURUSD']];
    }

    private function eventData(TradingAccount $master, string $reference, string $kind = 'open'): array
    {
        return ['event_id' => (string) Str::uuid(), 'master_account_id' => $master->id, 'position_ref' => $reference,
            'kind' => $kind, 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000];
    }

    private function process(array $data): CopyExecution
    {
        $id = $this->postJson('/api/v1/paper-events', $data)->assertAccepted()->json('event.id');
        $executions = CopyExecution::where('trade_event_id', $id)->get();
        foreach ($executions as $execution) {
            (new ProcessCopyExecution($execution->id))->handle(app(PaperAdapter::class));
        }

        return $executions->firstOrFail()->fresh();
    }

    public function test_free_copies_sixty_openings_then_blocks_only_new_openings_and_resets_next_utc_month(): void
    {
        [$owner, $master] = $this->scenario();
        for ($number = 1; $number <= 60; $number++) {
            $last = $this->eventData($master, 'position_'.$number);
            $this->assertSame('simulated', $this->process($last)->status);
        }
        $rejected = $this->process($this->eventData($master, 'position_61'));
        $this->assertSame('billing_trade_limit', $rejected->reason);
        $this->assertSame(60, BillingUsage::where('status', 'consumed')->count());
        $this->postJson('/api/v1/paper-events', $last)->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame('simulated', $this->process($this->eventData($master, 'position_1', 'close'))->status);
        $period = BillingUsagePeriod::where('user_id', $owner->id)->sole();
        $this->assertSame(60, $period->consumed_count);
        $this->assertSame(0, $period->reserved_count);

        $this->travelTo(now('UTC')->startOfMonth()->addMonth());

        $this->assertSame('simulated', $this->process($this->eventData($master, 'next_month'))->status);
        $this->assertSame(1, BillingUsagePeriod::where('user_id', $owner->id)->where('period_start', now('UTC')->toDateString())->sole()->consumed_count);
    }

    public function test_free_pair_limit_is_checked_on_create_and_reenable_without_preventing_disable(): void
    {
        [$owner, $master, , $firstRule] = $this->scenario();
        $secondFollower = $this->account($owner, 'second_follower');
        $this->postJson('/api/v1/rules', $this->ruleData($master, $secondFollower))->assertUnprocessable()->assertJsonValidationErrors('plan');
        $this->patchJson('/api/v1/rules/'.$firstRule['id'], ['enabled' => false])->assertOk();
        $this->postJson('/api/v1/rules', $this->ruleData($master, $secondFollower))->assertCreated();
        $this->patchJson('/api/v1/rules/'.$firstRule['id'], ['enabled' => true])->assertUnprocessable()->assertJsonValidationErrors('plan');
    }

    public function test_downgrade_keeps_existing_positions_manageable_and_counts_each_paid_follower_opening(): void
    {
        [$owner, $master, , $firstRule] = $this->scenario();
        $plan = BillingPlan::factory()->create(['max_copy_pairs' => 2, 'monthly_trade_limit' => 120]);
        $subscription = BillingSubscription::factory()->create(['user_id' => $owner->id, 'billing_plan_id' => $plan->id]);
        $secondFollower = $this->account($owner, 'paid_follower');
        $secondRule = $this->postJson('/api/v1/rules', $this->ruleData($master, $secondFollower))->assertCreated()->json();
        $this->process($this->eventData($master, 'paid_open'));
        $this->assertSame(2, BillingUsagePeriod::where('user_id', $owner->id)->sole()->consumed_count);
        $subscription->update(['status' => 'canceled', 'paid_until' => now()]);

        $this->process($this->eventData($master, 'after_downgrade'));

        $this->assertDatabaseHas('copy_executions', ['copy_rule_id' => $firstRule['id'], 'status' => 'simulated']);
        $this->assertDatabaseHas('copy_executions', ['copy_rule_id' => $secondRule['id'], 'status' => 'rejected', 'reason' => 'billing_pair_limit']);
        $this->process($this->eventData($master, 'paid_open', 'close'));
        $this->assertDatabaseMissing('paper_positions', ['position_ref' => 'paid_open', 'status' => 'open']);
        $this->assertSame(3, BillingUsagePeriod::where('user_id', $owner->id)->sole()->consumed_count);
    }

    public function test_registration_cannot_grant_admin_or_a_payment_customer(): void
    {
        $this->postJson('/api/v1/register', ['name' => 'Customer', 'email' => 'customer@example.com', 'password' => 'LongPassword123!',
            'password_confirmation' => 'LongPassword123!', 'is_admin' => true, 'stripe_customer_id' => 'cus_attacker'])->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'customer@example.com', 'is_admin' => false, 'stripe_customer_id' => null]);
    }
}
