<?php

namespace App\Services;

use App\Models\TradingAccount;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

class EconomicEquityReports
{
    private const MAX_WINDOWS = 5000;

    /** @param array{account_id:int,date_from:string,date_to:string} $filters */
    public function show(int $userId, array $filters): array
    {
        return DB::transaction(function () use ($userId, $filters): array {
            $account = TradingAccount::where('user_id', $userId)->findOrFail($filters['account_id'], ['id', 'name', 'platform', 'currency', 'mode']);
            $from = CarbonImmutable::parse($filters['date_from'], 'UTC')->startOfDay()->getTimestampMs();
            $to = min(CarbonImmutable::parse($filters['date_to'], 'UTC')->addDay()->getTimestampMs() - 1, now()->getTimestampMs());
            $query = $this->snapshots($userId, $account->id)->whereBetween('observed_at_ms', [$from, $to]);
            $daily = (clone $query)->selectRaw('MAX(observed_at_ms) as observed_ms')->groupByRaw('(observed_at_ms - (observed_at_ms % 86400000))');
            $rows = $this->snapshots($userId, $account->id)->whereIn('observed_at_ms', $daily)->orderBy('observed_at_ms')->limit(367)
                ->get(['source', 'currency', 'observed_at_ms', 'balance', 'equity', 'unrealized_pnl']);
            $series = [];
            $snapshotReason = (clone $query)->where('currency', '!=', $account->currency)->exists() ? 'currency_mismatch' : null;
            if ((clone $query)->where('source', '!=', $account->platform)->exists()) {
                $snapshotReason ??= 'source_mismatch';
            }
            foreach ($rows as $row) {
                if ($row->currency !== $account->currency || $row->source !== $account->platform) {
                    $snapshotReason ??= $row->currency !== $account->currency ? 'currency_mismatch' : 'source_mismatch';

                    continue;
                }
                try {
                    $point = ['date' => CarbonImmutable::createFromTimestampMs((int) $row->observed_at_ms, 'UTC')->toDateString(),
                        'observed_at' => self::iso((int) $row->observed_at_ms)];
                    foreach (['balance', 'equity', 'unrealized_pnl'] as $field) {
                        $point[$field] = FinancialLedger::decimal($row->{$field});
                    }
                    if (! BigDecimal::of($point['equity'])->isPositive()) {
                        $snapshotReason ??= 'non_positive_equity';
                    }
                    $series[] = $point;
                } catch (Throwable) {
                    $snapshotReason ??= 'invalid_snapshot';
                }
            }
            $periodFrom = $series === [] ? null : FinancialLedger::timestamp($series[0]['observed_at']);
            $periodTo = $series === [] ? null : FinancialLedger::timestamp($series[array_key_last($series)]['observed_at']);
            $checkFrom = $series === [] ? null : max(0, CarbonImmutable::parse($series[0]['date'], 'UTC')->getTimestampMs() - 5000);
            $checkTo = $series === [] ? null : CarbonImmutable::parse($series[array_key_last($series)]['date'], 'UTC')->addDay()->getTimestampMs() + 4999;
            $coverage = ['complete' => false, 'limited' => false];
            $reason = $snapshotReason;
            if (! in_array($account->platform, ['mt4', 'mt5', 'ctrader'], true)) {
                $reason = 'unsupported_account';
            }
            $reason ??= $series === [] ? 'no_snapshots' : (count($series) < 2 ? 'insufficient_snapshots' : null);
            if ($periodFrom !== null && $periodTo !== null && $periodFrom < $periodTo) {
                $coverage = $this->coverage($userId, $account, $checkFrom, $checkTo);
                $reason ??= $coverage['limited'] ? 'coverage_limit' : (! $coverage['complete'] ? 'coverage_incomplete' : null);
                $deals = DB::table('financial_deals')->useWritePdo()->where('user_id', $userId)->where('trading_account_id', $account->id)
                    ->whereBetween('occurred_at_ms', [$checkFrom, $checkTo]);
                if ((clone $deals)->where('currency', '!=', $account->currency)->exists()) {
                    $reason ??= 'currency_mismatch';
                }
                if ((clone $deals)->where('source', '!=', $account->platform)->exists()) {
                    $reason ??= 'source_mismatch';
                }
                if ((clone $deals)->where('conflicted', true)->exists()) {
                    $reason ??= 'ledger_conflict';
                }
                if ((clone $deals)->where('costs_complete', false)->exists()) {
                    $reason ??= 'costs_incomplete';
                }
                if ((clone $deals)->where('kind', 'cashflow')->exists()) {
                    $reason ??= 'cashflow_boundary_unavailable';
                }
            }
            $percent = $drawdown = null;
            if ($reason === null) {
                $first = BigDecimal::of($series[0]['equity']);
                $last = BigDecimal::of($series[array_key_last($series)]['equity']);
                $percent = (string) $last->minus($first)->multipliedBy(100)->dividedBy($first, 8, RoundingMode::HalfUp);
                $peak = $first;
                $maximum = BigDecimal::of('0.00000000');
                foreach ($series as $point) {
                    $equity = BigDecimal::of($point['equity']);
                    if ($equity->isGreaterThan($peak)) {
                        $peak = $equity;
                    }
                    $drop = $peak->minus($equity);
                    if ($drop->isGreaterThan($maximum)) {
                        $maximum = $drop;
                    }
                }
                $drawdown = (string) $maximum;
            }

            return ['generated_at' => now()->toISOString(), 'filters' => $filters,
                'account' => ['id' => $account->id, 'name' => $account->name, 'currency' => $account->currency, 'source' => $account->platform],
                'sampling' => ['unit' => 'utc_day', 'strategy' => 'last_observation', 'interpolated' => false], 'series' => $series,
                'calculation_period' => ['from' => $periodFrom === null ? null : self::iso($periodFrom), 'to' => $periodTo === null ? null : self::iso($periodTo)],
                'cashflow_check_period' => ['from' => $checkFrom === null ? null : self::iso($checkFrom), 'to' => $checkTo === null ? null : self::iso($checkTo), 'guard_seconds' => 5],
                'twr' => ['state' => $reason === null ? 'calculated' : 'unavailable', 'reason' => $reason, 'percent' => $percent],
                'coverage' => $coverage, 'observed_drawdown' => ['amount' => $drawdown, 'currency' => $account->currency],
                'limits' => ['max_days' => 366, 'max_points' => 366, 'max_coverage_windows' => self::MAX_WINDOWS],
                'notes' => ['La serie contiene soltanto l’ultima osservazione disponibile di ogni giorno UTC; i giorni mancanti non vengono interpolati.',
                    'Il rendimento riguarda esclusivamente il periodo tra la prima e l’ultima osservazione mostrate, non necessariamente tutto il filtro.',
                    'Il TWR viene calcolato solo senza flussi di capitale nel periodo e con copertura completa verificata; manca la prova delle valutazioni ai confini dei flussi.',
                    'Copertura, costi e flussi sono verificati nei giorni UTC dei campioni estremi, inclusi cinque secondi di margine operativo: le osservazioni non sono sincronizzate atomicamente con il broker.',
                    'Il margine operativo non costituisce una prova di simultaneità: questa metrica descrive i dati osservati e non un rendimento certificato.',
                    'Il drawdown usa soltanto i campioni osservati; non misura il massimo intraday. Nessuna conversione tra valute.']];
        });
    }

    private function snapshots(int $userId, int $accountId): Builder
    {
        return DB::table('financial_equity_snapshots')->useWritePdo()->where('user_id', $userId)->where('trading_account_id', $accountId);
    }

    /** Later incomplete evidence removes proof only from its own inclusive interval. */
    private function coverage(int $userId, TradingAccount $account, int $from, int $to): array
    {
        $windows = DB::table('financial_sync_windows')->useWritePdo()->where('user_id', $userId)->where('trading_account_id', $account->id)
            ->where('source', $account->platform)->where('from_ms', '<=', $to)->where('to_ms', '>=', $from)
            ->orderBy('evidence_version')->limit(self::MAX_WINDOWS + 1)->get(['from_ms', 'to_ms', 'complete']);
        if ($windows->count() > self::MAX_WINDOWS) {
            return ['complete' => false, 'limited' => true];
        }
        $ranges = [];
        foreach ($windows as $window) {
            $lo = max($from, (int) $window->from_ms);
            $hi = min($to, (int) $window->to_ms);
            if ($window->complete) {
                $ranges[] = [$lo, $hi];
                usort($ranges, fn (array $first, array $second): int => $first[0] <=> $second[0]);
                $merged = [];
                foreach ($ranges as [$start, $end]) {
                    $last = count($merged) - 1;
                    if ($last >= 0 && $start <= $merged[$last][1] + 1) {
                        $merged[$last][1] = max($merged[$last][1], $end);
                    } else {
                        $merged[] = [$start, $end];
                    }
                }
                $ranges = $merged;
            } else {
                $remaining = [];
                foreach ($ranges as [$start, $end]) {
                    if ($end < $lo || $start > $hi) {
                        $remaining[] = [$start, $end];
                    } else {
                        if ($start < $lo) {
                            $remaining[] = [$start, $lo - 1];
                        }
                        if ($end > $hi) {
                            $remaining[] = [$hi + 1, $end];
                        }
                    }
                }
                $ranges = $remaining;
            }
        }
        usort($ranges, fn (array $first, array $second): int => $first[0] <=> $second[0]);
        $coveredTo = $from - 1;
        foreach ($ranges as [$start, $end]) {
            if ($start > $coveredTo + 1) {
                break;
            }
            $coveredTo = max($coveredTo, $end);
        }

        return ['complete' => $coveredTo >= $to, 'limited' => false];
    }

    private static function iso(int $milliseconds): string
    {
        return CarbonImmutable::createFromTimestampMs($milliseconds, 'UTC')->toISOString();
    }
}
