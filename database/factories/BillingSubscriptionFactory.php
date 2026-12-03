<?php

namespace Database\Factories;

use App\Models\BillingPlan;
use App\Models\BillingSubscription;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BillingSubscription> */
class BillingSubscriptionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'billing_plan_id' => BillingPlan::factory(),
            'stripe_subscription_id' => 'sub_test_'.fake()->unique()->uuid(),
            'stripe_customer_id' => 'cus_test_'.fake()->uuid(),
            'stripe_price_id' => fn (array $attributes): string => BillingPlan::findOrFail($attributes['billing_plan_id'])->stripe_price_id,
            'status' => 'active',
            'plan_snapshot' => fn (array $attributes): array => BillingPlan::findOrFail($attributes['billing_plan_id'])->snapshot(),
            'paid_until' => now()->addMonth(),
            'current_period_end' => now()->addMonth(),
            'cancel_at_period_end' => false,
            'sync_version' => 0,
        ];
    }
}
