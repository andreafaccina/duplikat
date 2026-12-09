<?php

namespace Database\Factories;

use App\Models\CopyRule;
use App\Models\CTraderCommand;
use App\Models\CTraderCopy;
use App\Models\CTraderPendingOrder;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CTraderPendingOrder>
 */
class CTraderPendingOrderFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'place_command_id' => CTraderCommand::factory()->state(['kind' => 'open', 'status' => 'accepted']),
            'ctrader_copy_id' => fn (array $attributes): int => CTraderCommand::findOrFail($attributes['place_command_id'])->ctrader_copy_id,
            'copy_rule_id' => fn (array $attributes): int => CTraderCopy::findOrFail($attributes['ctrader_copy_id'])->copy_rule_id,
            'user_id' => fn (array $attributes): int => CopyRule::findOrFail($attributes['copy_rule_id'])->user_id,
            'follower_account_id' => fn (array $attributes): int => CopyRule::findOrFail($attributes['copy_rule_id'])->follower_account_id,
            'source_order_id' => (string) fake()->unique()->numberBetween(1000, 999999),
            'source_order' => [],
            'status' => 'unresolved',
        ];
    }
}
