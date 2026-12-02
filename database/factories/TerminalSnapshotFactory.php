<?php

namespace Database\Factories;

use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TerminalSnapshot>
 */
class TerminalSnapshotFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'terminal_link_id' => TerminalLink::factory()->online(),
            'account_state' => function (array $attributes): array {
                $link = TerminalLink::findOrFail($attributes['terminal_link_id']);

                return [
                    'platform' => $link->platform, 'login' => $link->login, 'server' => $link->server,
                    'demo' => true, 'hedged' => true, 'connected' => true, 'trade_allowed' => true,
                    'currency' => $link->account->currency,
                ];
            },
            'symbols' => [['name' => 'EURUSD', 'min_lot_micros' => 10000, 'max_lot_micros' => 100000000,
                'lot_step_micros' => 10000, 'contract_size' => '100000', 'digits' => 5]],
            'positions' => [],
            'continuity_ok' => true,
            'observed_at' => now(),
        ];
    }
}
