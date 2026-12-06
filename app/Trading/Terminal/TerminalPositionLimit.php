<?php

namespace App\Trading\Terminal;

use App\Models\CopyRule;
use App\Models\TerminalCommand;
use App\Models\TerminalCopy;
use App\Models\TerminalLink;

class TerminalPositionLimit
{
    /** @param list<int> $plannedCommands */
    public function occupied(TerminalLink $follower, int $excludedCopyId, int $maximum, array $plannedCommands = []): int
    {
        $positions = $follower->snapshot->positions;
        $occupied = count($positions);
        if ($occupied >= $maximum) {
            return $maximum;
        }
        $commands = TerminalCommand::where('user_id', $follower->user_id)->where('terminal_link_id', $follower->id)
            ->where('kind', 'open')->where('terminal_copy_id', '!=', $excludedCopyId)
            ->where(fn ($query) => $query->whereIn('status', ['dispatched', 'unknown'])
                ->orWhere(fn ($queued) => $queued->where('status', 'queued')->whereIn('id', $plannedCommands)))
            ->with('copy')->limit($maximum + 1)->get();
        if ($commands->count() > $maximum) {
            return $maximum;
        }
        $reserved = [];
        foreach ($commands as $command) {
            if ($command->copy->follower_ticket !== null && $command->copy->follower_ticket === ($command->payload['receipt_ticket'] ?? null)) {
                $reserved[$command->terminal_copy_id] = true;
            }
            if (! $this->represented($command->copy, $positions, $command) && ++$occupied >= $maximum) {
                return $maximum;
            }
        }
        $ghosts = TerminalCopy::where('user_id', $follower->user_id)
            ->whereIn('copy_rule_id', CopyRule::where('user_id', $follower->user_id)->where('follower_account_id', $follower->trading_account_id)->select('id'))
            ->where('follower_volume_micros', '>', 0)->whereNotIn('status', ['closed', 'externally_closed', 'ignored', 'rejected'])
            ->whereNotIn('id', array_keys($reserved))->limit($maximum + 1)->get();
        if ($ghosts->count() > $maximum) {
            return $maximum;
        }
        foreach ($ghosts as $copy) {
            if (! $this->represented($copy, $positions) && ++$occupied >= $maximum) {
                return $maximum;
            }
        }

        return $occupied;
    }

    private function represented(TerminalCopy $copy, array $positions, ?TerminalCommand $command = null): bool
    {
        $matches = array_filter($positions, function (array $position) use ($copy, $command): bool {
            if ($position['symbol'] !== ($copy->target_symbol ?? $copy->symbol) || $position['side'] !== $copy->side) {
                return false;
            }
            if ($command === null && $copy->follower_ticket !== null && $copy->follower_position_ref !== null
                && $position['ticket'] === $copy->follower_ticket && $position['position_ref'] === $copy->follower_position_ref) {
                return true;
            }
            if (! $command || $command->status === 'queued' || $position['magic'] !== $command->magic) {
                return false;
            }

            return str_starts_with((string) ($position['comment'] ?? ''), 'DK:'.substr($command->command_id, 0, 24))
                || ($command->error_code === 'filled_receipt_waiting_snapshot' && $position['ticket'] === ($command->payload['receipt_ticket'] ?? null));
        });

        return count($matches) === 1;
    }
}
