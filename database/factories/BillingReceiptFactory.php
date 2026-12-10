<?php

namespace Database\Factories;

use App\Models\BillingInvoice;
use App\Models\BillingReceipt;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BillingReceipt>
 */
class BillingReceiptFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'billing_invoice_id' => BillingInvoice::factory(),
            'user_id' => fn (array $attributes): int => BillingInvoice::findOrFail($attributes['billing_invoice_id'])->user_id,
            'provider' => 'stripe', 'provider_reference' => 'in_receipt_'.fake()->unique()->lexify('????????'),
            'amount_cents' => 100, 'currency' => 'eur', 'paid_at' => now(), 'delivery_status' => 'queued',
        ];
    }
}
