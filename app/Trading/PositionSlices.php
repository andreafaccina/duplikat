<?php

namespace App\Trading;

use App\Models\TradingAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class PositionSlices
{
    /**
     * Caller holds the owner lock. Every increase creates a separately accounted opening.
     * Reductions remove the newest slices first; a reversal closes old slices before creating a new identity.
     */
    public function expand(int $accountId, array $positions, bool $ctrader): array
    {
        $refs = array_map(fn (array $position): string => (string) ($ctrader ? $position['positionId'] : $position['position_ref']), $positions);
        $rows = DB::table('master_position_states')->where('trading_account_id', $accountId)
            ->where(fn ($query) => $query->where('active', true)->orWhereIn('position_ref', $refs))->get()->keyBy('position_ref');
        $netted = TradingAccount::whereKey($accountId)->value('account_type') === 'NETTED';
        $previousObservation = null;
        $observationLoaded = false;
        $result = [];
        $seen = [];
        foreach ($positions as $position) {
            $ref = (string) ($ctrader ? $position['positionId'] : $position['position_ref']);
            $volume = (int) ($ctrader ? $position['tradeData']['volume'] : $position['volume_micros']);
            $identity = $ctrader ? [(string) $position['tradeData']['symbolId'], (string) $position['tradeData']['tradeSide']]
                : [$position['symbol'], $position['side']];
            $openedAt = (int) ($ctrader ? ($position['tradeData']['openTimestamp'] ?? 0) : $position['opened_at']);
            $row = $rows->get($ref);
            $state = $row ? json_decode($row->state, true, flags: JSON_THROW_ON_ERROR) : ['identity' => $identity, 'sequence' => 0, 'slices' => []];
            $originalState = $state;
            $mismatch = $state['identity'] !== $identity && (! $netted || $state['identity'][0] !== $identity[0]);
            if ($state['identity'] !== $identity && ! $mismatch) {
                $state['identity'] = $identity;
                $state['slices'] = [];
            }
            $before = array_sum(array_column($state['slices'], 'volume'));
            if ($mismatch) {
                $volume = $before;
            }
            if ($volume > $before) {
                $sequence = $state['sequence']++;
                if ($sequence > 0 && ! $observationLoaded) {
                    $previousObservation = $ctrader
                        ? DB::table('broker_position_snapshots')->where('trading_account_id', $accountId)->value('observed_at')
                        : DB::table('terminal_snapshots as snapshot')->join('terminal_links as link', 'link.id', '=', 'snapshot.terminal_link_id')
                            ->where('link.trading_account_id', $accountId)->where('snapshot.continuity_ok', true)->value('snapshot.observed_at');
                    $observationLoaded = true;
                }
                $recent = $previousObservation !== null && CarbonImmutable::parse($previousObservation)->gt(now()->subSeconds(30))
                    && CarbonImmutable::parse($previousObservation)->lte(now()->addSeconds(5));
                $state['slices'][] = ['ref' => $sequence === 0 ? $ref : 'slice-'.substr(hash('sha256', $accountId.'|'.$ref.'|'.$sequence), 0, 40),
                    'volume' => $volume - $before, 'opened_at' => $sequence === 0 || ! $recent ? $openedAt : now()->getTimestampMs()];
            } elseif ($volume < $before) {
                $reduce = $before - $volume;
                for ($index = count($state['slices']) - 1; $index >= 0 && $reduce > 0; $index--) {
                    $take = min($reduce, $state['slices'][$index]['volume']);
                    $state['slices'][$index]['volume'] -= $take;
                    $reduce -= $take;
                }
                $state['slices'] = array_values(array_filter($state['slices'], fn (array $slice): bool => $slice['volume'] > 0));
            }
            $encoded = json_encode($state, JSON_THROW_ON_ERROR);
            if (! $row || $state !== $originalState) {
                DB::table('master_position_states')->updateOrInsert(['trading_account_id' => $accountId, 'position_ref' => $ref], ['state' => $encoded, 'active' => $volume > 0]);
            }
            foreach ($state['slices'] as $slice) {
                $entry = $position;
                if ($ctrader) {
                    $entry['positionId'] = $slice['ref'];
                    $entry['tradeData']['volume'] = $slice['volume'];
                    $entry['tradeData']['openTimestamp'] = $slice['opened_at'];
                } else {
                    $entry['position_ref'] = $slice['ref'];
                    $entry['volume_micros'] = $slice['volume'];
                    $entry['opened_at'] = $slice['opened_at'];
                }
                $result[$slice['ref']] = $entry;
            }
            $seen[$ref] = true;
        }
        foreach ($rows as $ref => $row) {
            if (! isset($seen[$ref])) {
                $state = json_decode($row->state, true, flags: JSON_THROW_ON_ERROR);
                if ($state['slices'] !== []) {
                    $state['slices'] = [];
                    DB::table('master_position_states')->where('id', $row->id)->update(['state' => json_encode($state, JSON_THROW_ON_ERROR), 'active' => false]);
                }
            }
        }

        return array_values($result);
    }
}
