<?php

namespace Database\Factories;

use App\Models\BillingCheckout;
use App\Models\BillingPlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BillingCheckout> */
class BillingCheckoutFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'billing_plan_id' => BillingPlan::factory(),
            'checkout_key' => fake()->unique()->uuid(),
            'request_key' => fake()->unique()->uuid(),
            'plan_snapshot' => fn (array $attributes): array => BillingPlan::findOrFail($attributes['billing_plan_id'])->snapshot(),
            'status' => 'creating',
            'expires_at' => null,
        ];
    }
}
