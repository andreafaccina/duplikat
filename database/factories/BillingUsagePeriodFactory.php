<?php

namespace Database\Factories;

use App\Models\BillingUsagePeriod;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BillingUsagePeriod> */
class BillingUsagePeriodFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'period_start' => now('UTC')->startOfMonth()->toDateString(),
            'reserved_count' => 0,
            'consumed_count' => 0,
        ];
    }
}
