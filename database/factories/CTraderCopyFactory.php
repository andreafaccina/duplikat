<?php

namespace Database\Factories;

use App\Models\CopyRule;
use App\Models\CTraderConnection;
use App\Models\CTraderCopy;
use App\Models\TradingAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CTraderCopy>
 */
class CTraderCopyFactory extends Factory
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
                $connection = CTraderConnection::factory()->create(['user_id' => $attributes['user_id']]);
                $common = ['user_id' => $attributes['user_id'], 'ctrader_connection_id' => $connection->id, 'platform' => 'ctrader', 'mode' => 'ctrader_demo', 'broker' => 'cTrader demo', 'account_type' => 'HEDGED'];
                $master = TradingAccount::create([...$common, 'name' => 'Master', 'login' => (string) fake()->unique()->numberBetween(1000, 999999)]);
                $follower = TradingAccount::create([...$common, 'name' => 'Follower', 'login' => (string) fake()->unique()->numberBetween(1000, 999999)]);

                return CopyRule::create(['user_id' => $attributes['user_id'], 'master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'multiplier_bps' => 10000, 'symbols' => ['EURUSD']])->id;
            },
            'master_position_id' => (string) fake()->unique()->numberBetween(1000, 999999),
            'symbol' => 'EURUSD',
            'master_initial_volume' => 1000000,
            'status' => 'observing',
        ];
    }
}
