<?php

namespace Database\Factories;

use App\Models\CopyRule;
use App\Models\TerminalCopy;
use App\Models\TerminalLink;
use App\Models\TerminalNettingLedger;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TerminalNettingLedger> */
class TerminalNettingLedgerFactory extends Factory
{
    public function definition(): array
    {
        return ['copy_rule_id' => fn (): int => TerminalCopy::factory()->create()->copy_rule_id,
            'user_id' => fn (array $attributes): int => CopyRule::findOrFail($attributes['copy_rule_id'])->user_id,
            'terminal_link_id' => function (array $attributes): int {
                $rule = CopyRule::findOrFail($attributes['copy_rule_id']);
                $link = TerminalLink::where('trading_account_id', $rule->follower_account_id)->firstOrFail();
                $link->account->update(['account_type' => 'NETTED']);

                return $link->id;
            }, 'symbol' => 'EURUSD', 'magic' => fake()->unique()->numberBetween(2000000000, 2147483647), 'status' => 'active',
            'state' => ['position_ref' => '0', 'ticket' => '0', 'side' => null, 'volume_micros' => 0, 'stop_loss' => '0', 'take_profit' => '0',
                'checked_ms' => now()->getTimestampMs(), 'seen_deals' => []]];
    }
}
