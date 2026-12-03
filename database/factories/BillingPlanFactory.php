<?php

namespace Database\Factories;

use App\Models\BillingPlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BillingPlan> */
class BillingPlanFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'code' => 'test-'.fake()->unique()->lexify('????????'),
            'name' => 'Test paid plan',
            'currency' => 'eur',
            'monthly_price_cents' => 100,
            'max_copy_pairs' => 5,
            'monthly_trade_limit' => 500,
            'active' => true,
            'stripe_price_id' => 'price_test_'.fake()->unique()->lexify('????????'),
        ];
    }
}
