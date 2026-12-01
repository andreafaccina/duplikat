<?php

namespace Database\Factories;

use App\Models\CTraderCommand;
use App\Models\CTraderCopy;
use App\Models\TradingAccount;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CTraderCommand>
 */
class CTraderCommandFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ctrader_copy_id' => CTraderCopy::factory(),
            'user_id' => fn (array $attributes): int => CTraderCopy::findOrFail($attributes['ctrader_copy_id'])->user_id,
            'ctrader_connection_id' => function (array $attributes): int {
                $copy = CTraderCopy::with('rule')->findOrFail($attributes['ctrader_copy_id']);

                return TradingAccount::findOrFail($copy->rule->master_account_id)->ctrader_connection_id;
            },
            'command_id' => (string) Str::uuid(),
            'kind' => 'open',
            'payload' => ['ctidTraderAccountId' => 100, 'symbolId' => 1, 'volume' => 1000000, 'orderType' => 'MARKET', 'tradeSide' => 'BUY'],
            'requested_volume' => 1000000,
            'status' => 'prepared',
        ];
    }
}
