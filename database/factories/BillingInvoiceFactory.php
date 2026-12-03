<?php

namespace Database\Factories;

use App\Models\BillingInvoice;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BillingInvoice> */
class BillingInvoiceFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'billing_subscription_id' => null,
            'stripe_invoice_id' => 'in_test_'.fake()->unique()->uuid(),
            'amount_paid' => 100,
            'currency' => 'eur',
            'status' => 'paid',
            'paid_at' => now(),
        ];
    }
}
