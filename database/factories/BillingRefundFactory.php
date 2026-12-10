<?php

namespace Database\Factories;

use App\Models\BillingInvoice;
use App\Models\BillingRefund;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BillingRefund>
 */
class BillingRefundFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(), 'administrator_id' => User::factory()->state(['is_admin' => true]),
            'billing_invoice_id' => fn (array $attributes) => BillingInvoice::factory()->create(['user_id' => $attributes['user_id']])->id,
            'request_key' => (string) Str::uuid(), 'refund_key' => (string) Str::uuid(), 'provider' => 'stripe', 'status' => 'pending',
            'amount_cents' => 100, 'currency' => 'eur', 'reason' => 'Customer request', 'submitted_at' => now(),
        ];
    }
}
