<?php

namespace Database\Factories;

use App\Models\BillingWebhookEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BillingWebhookEvent> */
class BillingWebhookEventFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'stripe_event_id' => 'evt_test_'.fake()->unique()->uuid(),
            'type' => 'invoice.paid',
            'payload_hash' => hash('sha256', fake()->uuid()),
            'stripe_created' => now()->getTimestamp(),
            'status' => 'received',
        ];
    }
}
