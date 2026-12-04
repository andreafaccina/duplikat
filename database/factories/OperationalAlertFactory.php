<?php

namespace Database\Factories;

use App\Models\OperationalAlert;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OperationalAlert>
 */
class OperationalAlertFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'fingerprint' => 'test:'.fake()->uuid(),
            'code' => 'connection_offline',
            'source' => 'terminals',
            'entity_id' => null,
            'severity' => 'warning',
            'issue_count' => 1,
            'status' => 'active',
            'generation' => 1,
            'first_seen_at' => now()->subMinutes(3),
            'last_seen_at' => now(),
            'activated_at' => now()->subMinute(),
        ];
    }

    public function pending(): static
    {
        return $this->state(fn (): array => ['status' => 'pending', 'activated_at' => null]);
    }

    public function resolved(): static
    {
        return $this->state(fn (): array => ['status' => 'resolved', 'resolved_at' => now()]);
    }
}
