<?php

namespace App\Trading\Terminal;

use App\Models\TerminalCommand;
use App\Models\TerminalLink;

class TerminalSymbolExposure
{
    /** @param list<int> $plannedCommands */
    public function occupied(TerminalLink $follower, string $symbol, int $excludedCopyId, int $budget, array $plannedCommands = []): int
    {
        $exposure = 0;
        foreach ($follower->snapshot->positions as $position) {
            if ($position['symbol'] === $symbol) {
                $exposure += $position['volume_micros'];
                if ($exposure > $budget) {
                    return $exposure;
                }
            }
        }
        $commands = TerminalCommand::where('user_id', $follower->user_id)->where('terminal_link_id', $follower->id)
            ->where('kind', 'open')->where('terminal_copy_id', '!=', $excludedCopyId)
            ->where(fn ($query) => $query->whereIn('status', ['dispatched', 'unknown'])
                ->orWhere(fn ($queued) => $queued->where('status', 'queued')->whereIn('id', $plannedCommands)))
            ->cursor(['id', 'payload', 'requested_volume_micros']);
        foreach ($commands as $command) {
            $target = $command->payload['symbol'] ?? null;
            if (! is_string($target)) {
                return $budget + 1;
            }
            if ($target === $symbol) {
                $exposure += $command->requested_volume_micros;
                if ($exposure > $budget) {
                    return $exposure;
                }
            }
        }

        return $exposure;
    }
}
