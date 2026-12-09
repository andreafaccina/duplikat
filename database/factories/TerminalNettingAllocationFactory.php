<?php

namespace Database\Factories;

use App\Models\TerminalCopy;
use App\Models\TerminalNettingAllocation;
use App\Models\TerminalNettingLedger;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TerminalNettingAllocation> */
class TerminalNettingAllocationFactory extends Factory
{
    public function definition(): array
    {
        return ['terminal_netting_ledger_id' => TerminalNettingLedger::factory(),
            'terminal_copy_id' => function (array $attributes): int {
                $ledger = TerminalNettingLedger::findOrFail($attributes['terminal_netting_ledger_id']);

                return TerminalCopy::factory()->create(['copy_rule_id' => $ledger->copy_rule_id, 'user_id' => $ledger->user_id])->id;
            }, 'initial_volume_micros' => 100000, 'volume_micros' => 100000];
    }
}
