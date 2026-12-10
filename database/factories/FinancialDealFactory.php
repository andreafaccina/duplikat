<?php

namespace Database\Factories;

use App\Models\FinancialDeal;
use App\Models\TradingAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FinancialDeal>
 */
class FinancialDealFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'trading_account_id' => fn () => TerminalLinkFactory::new()->online()->create()->trading_account_id,
            'user_id' => fn (array $attributes) => TradingAccount::findOrFail($attributes['trading_account_id'])->user_id,
            'source' => 'mt5', 'external_id' => fake()->unique()->numerify('##########'),
            'occurred_at_ms' => now()->subMinute()->getTimestampMs(), 'source_revision' => null,
            'kind' => 'close', 'basis' => 'deal_cashflow', 'position_ref' => '100', 'order_ref' => null,
            'symbol' => 'EURUSD', 'side' => 'sell', 'volume' => '0.10000000', 'volume_unit' => 'lots', 'price' => '1.1200000000',
            'currency' => fn (array $attributes) => TradingAccount::findOrFail($attributes['trading_account_id'])->currency,
            'gross_profit' => '10.00000000', 'commission' => '-1.00000000', 'swap' => '0.00000000', 'fee' => '0.00000000',
            'cashflow' => '0.00000000', 'costs_complete' => true, 'conflicted' => false, 'content_hash' => hash('sha256', fake()->uuid()),
        ];
    }
}
