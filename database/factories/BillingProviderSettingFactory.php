<?php

namespace Database\Factories;

use App\Models\BillingProviderSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BillingProviderSetting>
 */
class BillingProviderSettingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => 'provider_'.fake()->unique()->numerify('######'),
            'name' => 'Test payment provider',
            'enabled' => false,
        ];
    }
}
