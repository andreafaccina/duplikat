<?php

namespace Database\Factories;

use App\Models\BillingUsage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BillingUsage> */
class BillingUsageFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'reference' => 'test:'.fake()->unique()->uuid(),
            'period_start' => now('UTC')->startOfMonth()->toDateString(),
            'status' => 'reserved',
        ];
    }
}
