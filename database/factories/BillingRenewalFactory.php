<?php

namespace Database\Factories;

use App\Models\BillingMandate;
use App\Models\BillingRenewal;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BillingRenewal>
 */
class BillingRenewalFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'billing_mandate_id' => BillingMandate::factory(),
            'billing_subscription_id' => fn (array $attributes): int => BillingMandate::findOrFail($attributes['billing_mandate_id'])->billing_subscription_id,
            'user_id' => fn (array $attributes): int => BillingMandate::findOrFail($attributes['billing_mandate_id'])->user_id,
            'period_key' => now('UTC')->format('Y-m'), 'request_key' => (string) Str::uuid(), 'amount_cents' => 1999, 'currency' => 'eur',
            'status' => 'submitting', 'due_at' => now('UTC'), 'period_end' => now('UTC')->addMonthNoOverflow(),
        ];
    }
}
