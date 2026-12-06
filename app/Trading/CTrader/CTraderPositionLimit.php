<?php

namespace App\Trading\CTrader;

use App\Models\CopyRule;
use App\Models\CTraderCommand;
use App\Models\CTraderCopy;
use App\Models\TradingAccount;

class CTraderPositionLimit
{
    public function occupied(TradingAccount $follower, int $excludedCopyId, array $positions, int $maximum): int
    {
        $occupied = count($positions);
        if ($occupied >= $maximum) {
            return $maximum;
        }
        $rules = CopyRule::where('user_id', $follower->user_id)->where('follower_account_id', $follower->id)->select('id');
        $commands = CTraderCommand::where('user_id', $follower->user_id)->where('kind', 'open')->where('ctrader_copy_id', '!=', $excludedCopyId)
            ->whereIn('ctrader_copy_id', CTraderCopy::where('user_id', $follower->user_id)->whereIn('copy_rule_id', clone $rules)->select('id'))
            ->whereIn('status', ['prepared', 'submitting', 'submitted', 'accepted', 'partially_filled', 'unknown'])
            ->with('copy')->limit($maximum + 1)->get();
        if ($commands->count() > $maximum) {
            return $maximum;
        }
        $reserved = [];
        $knownPositions = [];
        foreach ($commands as $command) {
            $knownPosition = $command->broker_position_id;
            if ($knownPosition !== null && $knownPosition === $command->copy->follower_position_id) {
                $reserved[$command->ctrader_copy_id] = true;
            }
            if ($knownPosition !== null && isset($knownPositions[$knownPosition])) {
                continue;
            }
            if ($knownPosition !== null) {
                $knownPositions[$knownPosition] = true;
            }
            if (! $this->representedPosition($command->copy, $positions, $command) && ++$occupied >= $maximum) {
                return $maximum;
            }
        }
        $ghosts = CTraderCopy::where('user_id', $follower->user_id)
            ->whereIn('copy_rule_id', $rules)->where('follower_volume', '>', 0)->whereNotIn('status', ['closed', 'externally_closed', 'ignored', 'rejected'])
            ->whereNotIn('id', array_keys($reserved))->limit($maximum + 1)->get();
        if ($ghosts->count() > $maximum) {
            return $maximum;
        }
        foreach ($ghosts as $ghost) {
            if (! $this->representedPosition($ghost, $positions) && ++$occupied >= $maximum) {
                return $maximum;
            }
        }

        return $occupied;
    }

    private function representedPosition(CTraderCopy $copy, array $positions, ?CTraderCommand $command = null): bool
    {
        $id = $copy->follower_position_id ?? $command?->broker_position_id;
        $symbol = $copy->target_broker_symbol_id ?? ($command?->payload['symbolId'] ?? null);
        $side = $copy->source_side ?? ($command ? $this->side(['tradeData' => $command->payload]) : null);
        if ($symbol === null || $side === null || ($id === null && $command === null)) {
            return false;
        }
        $matches = array_filter($positions, fn (array $position): bool => (string) ($position['tradeData']['symbolId'] ?? '') === (string) $symbol
            && $this->side($position) === $side && ($id === null || (string) ($position['positionId'] ?? '') === (string) $id)
            && ($command === null || ($position['tradeData']['label'] ?? null) === 'dk-'.$command->command_id));

        return count($matches) === 1;
    }

    private function side(array $position): ?int
    {
        return match ($position['tradeData']['tradeSide'] ?? null) {
            1, '1', 'BUY' => 1,
            2, '2', 'SELL' => 2,
            default => null,
        };
    }
}
