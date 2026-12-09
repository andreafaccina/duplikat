<?php

namespace Database\Factories;

use App\Models\TerminalNettingAllocation;
use App\Models\TerminalNettingCommand;
use App\Models\TerminalNettingLedger;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<TerminalNettingCommand> */
class TerminalNettingCommandFactory extends Factory
{
    public function definition(): array
    {
        return ['terminal_netting_ledger_id' => TerminalNettingLedger::factory(),
            'terminal_copy_id' => fn (array $attributes): int => TerminalNettingAllocation::factory()->create(['terminal_netting_ledger_id' => $attributes['terminal_netting_ledger_id']])->terminal_copy_id,
            'user_id' => fn (array $attributes): int => TerminalNettingLedger::findOrFail($attributes['terminal_netting_ledger_id'])->user_id,
            'terminal_link_id' => fn (array $attributes): int => TerminalNettingLedger::findOrFail($attributes['terminal_netting_ledger_id'])->terminal_link_id,
            'command_id' => (string) Str::uuid(), 'kind' => 'open', 'status' => 'queued', 'requested_volume_micros' => 100000, 'confirmed_volume_micros' => 0,
            'payload' => ['side' => 'buy', 'stop_loss' => '0', 'take_profit' => '0', 'rule_version' => 0]];
    }
}
