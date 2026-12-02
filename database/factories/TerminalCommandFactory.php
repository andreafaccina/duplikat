<?php

namespace Database\Factories;

use App\Models\TerminalCommand;
use App\Models\TerminalCopy;
use App\Models\TerminalLink;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TerminalCommand>
 */
class TerminalCommandFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'terminal_copy_id' => TerminalCopy::factory(),
            'user_id' => fn (array $attributes): int => TerminalCopy::findOrFail($attributes['terminal_copy_id'])->user_id,
            'terminal_link_id' => function (array $attributes): int {
                $copy = TerminalCopy::with('rule')->findOrFail($attributes['terminal_copy_id']);

                return TerminalLink::where('trading_account_id', $copy->rule->follower_account_id)->firstOrFail()->id;
            },
            'command_id' => (string) Str::uuid(),
            'kind' => 'open',
            'status' => 'queued',
            'magic' => null,
            'requested_volume_micros' => 100000,
            'before_volume_micros' => 0,
            'payload' => function (array $attributes): array {
                $copy = TerminalCopy::findOrFail($attributes['terminal_copy_id']);

                return ['symbol' => $copy->symbol, 'side' => $copy->side, 'ticket' => '0',
                    'volume_micros' => $attributes['requested_volume_micros'],
                    'stop_loss' => '0', 'take_profit' => '0', 'magic' => 0];
            },
        ];
    }
}
