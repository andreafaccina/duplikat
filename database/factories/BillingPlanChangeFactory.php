<?php

namespace Database\Factories;

use App\Models\BillingPlan;
use App\Models\BillingPlanChange;
use App\Models\BillingSubscription;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BillingPlanChange>
 */
class BillingPlanChangeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'billing_subscription_id' => BillingSubscription::factory(),
            'user_id' => fn (array $attributes): int => BillingSubscription::findOrFail($attributes['billing_subscription_id'])->user_id,
            'billing_plan_id' => BillingPlan::factory(), 'change_key' => (string) Str::uuid(), 'provider' => 'stripe', 'status' => 'quoted',
            'previous_snapshot' => fn (array $attributes): array => BillingSubscription::findOrFail($attributes['billing_subscription_id'])->plan_snapshot,
            'target_snapshot' => fn (array $attributes): array => BillingPlan::findOrFail($attributes['billing_plan_id'])->snapshot(),
            'subscription_version' => 0, 'amount_due_cents' => 50, 'quoted_total_cents' => 50,
            'effective_at' => now(), 'proration_at' => now(), 'expires_at' => now()->addMinutes(15),
        ];
    }
}
