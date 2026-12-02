<?php

namespace Database\Factories;

use App\Models\CopyRule;
use App\Models\TerminalCopy;
use App\Models\TerminalLink;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TerminalCopy>
 */
class TerminalCopyFactory extends Factory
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
            'copy_rule_id' => function (array $attributes): int {
                $master = TerminalLink::factory()->online()->create(['user_id' => $attributes['user_id']]);
                $follower = TerminalLink::factory()->online()->create(['user_id' => $attributes['user_id']]);

                return CopyRule::create([
                    'user_id' => $attributes['user_id'], 'master_account_id' => $master->trading_account_id,
                    'follower_account_id' => $follower->trading_account_id, 'multiplier_bps' => 10000,
                    'symbols' => ['EURUSD'], 'enabled' => true,
                ])->id;
            },
            'source_position_ref' => 'source-'.Str::uuid(),
            'follower_position_ref' => null,
            'follower_ticket' => null,
            'symbol' => 'EURUSD',
            'side' => 'buy',
            'source_initial_volume_micros' => 100000,
            'follower_initial_volume_micros' => 0,
            'follower_volume_micros' => 0,
            'status' => 'observing',
        ];
    }
}
