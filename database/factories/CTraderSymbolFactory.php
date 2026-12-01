<?php

namespace Database\Factories;

use App\Models\CTraderConnection;
use App\Models\CTraderSymbol;
use App\Models\TradingAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CTraderSymbol>
 */
class CTraderSymbolFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'trading_account_id' => function (): int {
                $connection = CTraderConnection::factory()->create();

                return TradingAccount::create([
                    'user_id' => $connection->user_id, 'ctrader_connection_id' => $connection->id,
                    'name' => 'Demo', 'platform' => 'ctrader', 'mode' => 'ctrader_demo',
                    'broker' => 'cTrader demo', 'login' => (string) fake()->unique()->numberBetween(1000, 999999),
                    'account_type' => 'HEDGED',
                ])->id;
            },
            'broker_symbol_id' => '1',
            'name' => 'EURUSD',
            'lot_size' => 10000000,
            'min_volume' => 100000,
            'max_volume' => 1000000000,
            'step_volume' => 100000,
            'enabled' => true,
            'details_at' => now(),
        ];
    }
}
