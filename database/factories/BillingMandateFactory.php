<?php

namespace Database\Factories;

use App\Models\BillingMandate;
use App\Models\BillingSubscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BillingMandate>
 */
class BillingMandateFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'billing_subscription_id' => BillingSubscription::factory()->state(['provider' => 'bancasella', 'stripe_subscription_id' => null, 'stripe_customer_id' => null, 'stripe_price_id' => null]),
            'user_id' => fn (array $attributes): int => BillingSubscription::findOrFail($attributes['billing_subscription_id'])->user_id,
            'first_payment_id' => (string) fake()->unique()->numberBetween(10000000, 99999999),
            'shop_login' => 'GESPAY12345', 'token' => 'TOKEN_DEMO_12345', 'status' => 'active', 'amount_cents' => 1999, 'currency' => 'eur',
            'anchor_day' => now('UTC')->day, 'frequency_days' => 28, 'consent_at' => now('UTC'), 'consent_version' => 'axerve-monthly-v1',
            'agreement_expires_at' => now('UTC')->addYear(), 'next_charge_at' => now('UTC')->addMonthNoOverflow(),
        ];
    }
}
