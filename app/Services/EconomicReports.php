<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;
use Throwable;

class EconomicReports
{
    public const MAX_ROWS = 20000;

    public const CSV_ROWS = 10000;

    public const COLUMNS = ['id', 'source', 'external_id', 'occurred_at', 'account_id', 'account_name', 'rule_id', 'attribution', 'basis',
        'kind', 'symbol', 'side', 'volume', 'volume_unit', 'price', 'currency', 'gross_profit', 'commission', 'swap', 'fee', 'cashflow', 'net_profit', 'costs_complete', 'conflicted'];

    private const ZERO = '0.00000000';

    public function summary(int $userId, array $filters): array
    {
        return DB::transaction(function () use ($userId, $filters): array {
            $currencies = $accounts = [];
            $lastId = $count = 0;
            do {
                $rows = $this->query($userId, $filters)->where('deal.id', '>', $lastId)->orderBy('deal.id')->limit(500)->get();
                foreach ($rows as $row) {
                    if (++$count > self::MAX_ROWS) {
                        throw ValidationException::withMessages(['report' => 'Il periodo supera 20.000 movimenti. Riduci il periodo o seleziona un conto.']);
                    }
                    $lastId = (int) $row->id;
                    $currencies[$row->currency] ??= $this->bucket($row->currency);
                    $accountKey = $row->account_id.'|'.$row->currency;
                    $accounts[$accountKey] ??= [...$this->bucket($row->currency), 'account_id' => (int) $row->account_id];
                    $this->add($currencies[$row->currency], $row, true);
                    $this->add($accounts[$accountKey], $row, false);
                }
            } while ($rows->count() === 500);
            $accountMetadata = $this->accounts($userId, $filters);
            foreach ($accountMetadata as &$metadata) {
                foreach ($accounts as $bucket) {
                    if ($metadata['id'] === $bucket['account_id'] && $bucket['conflict_deals'] > 0) {
                        $metadata['coverage_complete'] = false;
                    }
                }
            }
            unset($metadata);
            $coverageByAccount = array_column($accountMetadata, 'coverage_complete', 'id');
            $complete = $accountMetadata !== [] && ! in_array(false, $coverageByAccount, true);
            foreach ($currencies as &$bucket) {
                $matching = array_filter($accountMetadata, fn (array $metadata): bool => $metadata['currency'] === $bucket['currency']);
                $bucket['coverage_complete'] = $matching !== [] && ! array_any($matching, fn (array $metadata): bool => ! $metadata['coverage_complete']);
            }
            unset($bucket);
            foreach ($accounts as &$bucket) {
                $bucket['coverage_complete'] = $coverageByAccount[$bucket['account_id']] ?? false;
            }
            unset($bucket);
            ksort($currencies);

            return ['generated_at' => now()->toISOString(), 'filters' => $filters,
                'currencies' => array_values(array_map($this->finish(...), $currencies)),
                'account_results' => array_values(array_map($this->finish(...), $accounts)), 'accounts' => $accountMetadata,
                'coverage_complete' => $complete, 'limited' => false,
                'limits' => ['max_days' => 366, 'max_rows' => self::MAX_ROWS, 'csv_rows' => self::CSV_ROWS],
                'notes' => ['Importi nella valuta originale del conto: nessuna somma o conversione tra valute.',
                    'I risultati riguardano soltanto i movimenti importati; verificare copertura e conflitti prima di usarli come totale del periodo.',
                    'Costi negativi, rimborsi positivi; depositi e prelievi restano flussi di capitale separati dal profitto.',
                    'Il lordo aggregato comprende le operazioni di trading; rettifiche, interessi e altre voci economiche sono separati e concorrono al netto.',
                    'Win rate e profit factor usano il profitto lordo dei singoli fill di chiusura, non il risultato finale delle posizioni.',
                    'La curva parte da zero e il drawdown usa il risultato realizzato a fine giornata, inclusi i costi di apertura: non è equity broker o rendimento percentuale.',
                    'MT4 riconosce le operazioni alla chiusura; MT5 e cTrader registrano i costi dei deal quando rilevati. Le basi sono indicate su ogni riga.',
                    'Ogni risposta è una lettura indipendente del registro corrente; revisioni successive possono modificare i risultati.']];
        });
    }

    public function page(int $userId, array $filters, ?Cursor $cursor): array
    {
        $query = $this->query($userId, $filters);
        if ($cursor !== null) {
            $time = (int) $cursor->parameter('occurred_at_ms');
            $id = (int) $cursor->parameter('id');
            $query->where(fn (Builder $query) => $query->where('deal.occurred_at_ms', '<', $time)
                ->orWhere(fn (Builder $query) => $query->where('deal.occurred_at_ms', $time)->where('deal.id', '<', $id)));
        }
        $rows = $query->orderByDesc('deal.occurred_at_ms')->orderByDesc('deal.id')->limit(51)->get();
        $page = $rows->take(50);
        $last = $page->last();

        return ['generated_at' => now()->toISOString(), 'filters' => $filters, 'data' => $page->map($this->row(...))->values()->all(),
            'next_cursor' => $rows->count() > 50 ? (new Cursor(['occurred_at_ms' => (int) $last->occurred_at_ms, 'id' => (int) $last->id]))->encode() : null];
    }

    public function export(int $userId, array $filters): array
    {
        $rows = $this->query($userId, $filters)->orderByDesc('deal.occurred_at_ms')->orderByDesc('deal.id')->limit(self::CSV_ROWS + 1)->get();
        if ($rows->count() > self::CSV_ROWS) {
            throw ValidationException::withMessages(['export' => 'Il CSV supera 10.000 movimenti. Riduci il periodo o seleziona un conto.']);
        }

        return $rows->map($this->row(...))->all();
    }

    private function query(int $userId, array $filters): Builder
    {
        $query = DB::table('financial_deals as deal')->useWritePdo()->join('trading_accounts as account', 'account.id', '=', 'deal.trading_account_id')
            ->where('deal.user_id', $userId)->where('account.user_id', $userId)->whereColumn('account.platform', 'deal.source')
            ->where('deal.occurred_at_ms', '>=', $this->start($filters))->where('deal.occurred_at_ms', '<=', $this->end($filters))
            ->where(fn (Builder $query) => $query->whereNull('deal.copy_rule_id')->orWhereExists(function (Builder $rule) use ($userId): void {
                $rule->selectRaw('1')->from('copy_rules as rule')->join('trading_accounts as master', 'master.id', '=', 'rule.master_account_id')
                    ->whereColumn('rule.id', 'deal.copy_rule_id')->whereColumn('rule.follower_account_id', 'deal.trading_account_id')
                    ->where('rule.user_id', $userId)->where('master.user_id', $userId);
            }));
        foreach (['account_id' => 'deal.trading_account_id', 'rule_id' => 'deal.copy_rule_id', 'symbol' => 'deal.symbol', 'currency' => 'deal.currency'] as $name => $column) {
            if (isset($filters[$name])) {
                $query->where($column, $filters[$name]);
            }
        }
        if ($filters['source'] !== 'all') {
            $query->where('deal.source', $filters['source']);
        }
        if ($filters['scope'] === 'copied') {
            $query->whereNotNull('deal.copy_rule_id');
        }

        return $query->select(['deal.id', 'deal.source', 'deal.external_id', 'deal.occurred_at_ms', 'deal.trading_account_id as account_id',
            'account.name as account_name', 'deal.copy_rule_id as rule_id', 'deal.basis', 'deal.kind', 'deal.symbol', 'deal.side', 'deal.volume',
            'deal.volume_unit', 'deal.price', 'deal.currency', 'deal.gross_profit', 'deal.commission', 'deal.swap', 'deal.fee', 'deal.cashflow',
            'deal.costs_complete', 'deal.conflicted']);
    }

    private function row(stdClass $row): array
    {
        $complete = (bool) $row->costs_complete && ! (bool) $row->conflicted;

        return ['id' => (int) $row->id, 'source' => $row->source, 'external_id' => $row->external_id,
            'occurred_at' => CarbonImmutable::createFromTimestampMs((int) $row->occurred_at_ms, 'UTC')->toISOString(),
            'account_id' => (int) $row->account_id, 'account_name' => $row->account_name, 'rule_id' => $row->rule_id === null ? null : (int) $row->rule_id,
            'attribution' => $row->rule_id === null ? 'unattributed' : 'copied', 'basis' => $row->basis, 'kind' => $row->kind,
            'symbol' => $row->symbol, 'side' => $row->side, 'volume' => $row->volume, 'volume_unit' => $row->volume_unit, 'price' => $row->price,
            'currency' => $row->currency, 'gross_profit' => $row->gross_profit, 'commission' => $row->commission, 'swap' => $row->swap,
            'fee' => $row->fee, 'cashflow' => $row->cashflow, 'net_profit' => $complete ? $this->net((array) $row) : null,
            'costs_complete' => (bool) $row->costs_complete, 'conflicted' => (bool) $row->conflicted];
    }

    private function bucket(string $currency): array
    {
        return ['currency' => $currency, 'deal_count' => 0, 'closed_deals' => 0, 'winning_closed_deals' => 0, 'losing_closed_deals' => 0,
            'flat_closed_deals' => 0, 'gross_profit' => self::ZERO, 'commission' => self::ZERO, 'swap' => self::ZERO, 'fee' => self::ZERO,
            'cashflow' => self::ZERO, 'adjustments' => self::ZERO, 'observed_net_profit' => self::ZERO, 'complete_costs' => true, 'unverified_deals' => 0, 'conflict_deals' => 0,
            '_gains' => self::ZERO, '_losses' => self::ZERO, '_days' => []];
    }

    private function add(array &$bucket, stdClass $row, bool $daily): void
    {
        $bucket['deal_count']++;
        $date = CarbonImmutable::createFromTimestampMs((int) $row->occurred_at_ms, 'UTC')->toDateString();
        if ($daily) {
            $bucket['_days'][$date] ??= ['date' => $date, 'gross_profit' => self::ZERO, 'adjustments' => self::ZERO, 'observed_net_profit' => self::ZERO, '_complete' => true, '_conflicted' => false];
            $bucket['_days'][$date]['_complete'] = $bucket['_days'][$date]['_complete'] && (bool) $row->costs_complete && ! (bool) $row->conflicted;
            $bucket['_days'][$date]['_conflicted'] = $bucket['_days'][$date]['_conflicted'] || (bool) $row->conflicted;
        }
        if ($row->conflicted || ! $row->costs_complete) {
            $bucket['complete_costs'] = false;
            $bucket['unverified_deals']++;
        }
        if ($row->conflicted) {
            $bucket['conflict_deals']++;

            return;
        }
        foreach (FinancialLedger::MONEY as $field) {
            if ($field === 'gross_profit' && $row->kind === 'adjustment') {
                continue;
            }
            $bucket[$field] = (string) BigDecimal::of($bucket[$field])->plus($row->{$field});
        }
        if ($row->kind === 'adjustment') {
            $bucket['adjustments'] = (string) BigDecimal::of($bucket['adjustments'])->plus($row->gross_profit);
        }
        $net = $this->net((array) $row);
        $bucket['observed_net_profit'] = (string) BigDecimal::of($bucket['observed_net_profit'])->plus($net);
        if ($row->kind === 'close') {
            $bucket['closed_deals']++;
            $gross = BigDecimal::of($row->gross_profit);
            $bucket[$gross->isZero() ? 'flat_closed_deals' : ($gross->isPositive() ? 'winning_closed_deals' : 'losing_closed_deals')]++;
            $field = $gross->isNegative() ? '_losses' : '_gains';
            $bucket[$field] = (string) BigDecimal::of($bucket[$field])->plus($gross->abs());
        }
        if ($daily) {
            $day = &$bucket['_days'][$date];
            $field = $row->kind === 'adjustment' ? 'adjustments' : 'gross_profit';
            $day[$field] = (string) BigDecimal::of($day[$field])->plus($row->gross_profit);
            $day['observed_net_profit'] = (string) BigDecimal::of($day['observed_net_profit'])->plus($net);
            $day['_complete'] = $day['_complete'] && (bool) $row->costs_complete;
        }
    }

    private function finish(array $bucket): array
    {
        $bucket['net_profit'] = $bucket['complete_costs'] ? $bucket['observed_net_profit'] : null;
        $bucket['win_rate'] = $bucket['closed_deals'] === 0 ? null : (string) BigDecimal::of($bucket['winning_closed_deals'])->multipliedBy(100)
            ->dividedBy($bucket['closed_deals'], 2, RoundingMode::HalfUp);
        $bucket['profit_factor'] = BigDecimal::of($bucket['_losses'])->isZero() ? null : (string) BigDecimal::of($bucket['_gains'])->dividedBy($bucket['_losses'], 8, RoundingMode::HalfUp);
        $bucket['curve'] = [];
        $cumulative = $peak = $maximum = BigDecimal::of(self::ZERO);
        ksort($bucket['_days']);
        foreach ($bucket['_days'] as $day) {
            $cumulative = $cumulative->plus($day['observed_net_profit']);
            if ($cumulative->isGreaterThan($peak)) {
                $peak = $cumulative;
            }
            $drawdown = $peak->minus($cumulative);
            if ($drawdown->isGreaterThan($maximum)) {
                $maximum = $drawdown;
            }
            $bucket['curve'][] = ['date' => $day['date'], 'gross_profit' => $day['_conflicted'] ? null : $day['gross_profit'], 'adjustments' => $day['_conflicted'] ? null : $day['adjustments'],
                'observed_net_profit' => $day['observed_net_profit'], 'net_profit' => $day['_complete'] ? $day['observed_net_profit'] : null,
                'cumulative_net_profit' => $bucket['complete_costs'] ? (string) $cumulative : null,
                'drawdown' => $bucket['complete_costs'] ? (string) $drawdown : null];
        }
        $bucket['max_drawdown'] = $bucket['complete_costs'] && $bucket['curve'] !== [] ? (string) $maximum : null;
        if (! $bucket['complete_costs']) {
            $bucket['commission'] = $bucket['swap'] = $bucket['fee'] = null;
        }
        if ($bucket['conflict_deals'] > 0) {
            $bucket['gross_profit'] = $bucket['cashflow'] = $bucket['adjustments'] = null;
        }
        unset($bucket['_days'], $bucket['_gains'], $bucket['_losses']);

        return $bucket;
    }

    private function net(array $row): string
    {
        return (string) BigDecimal::of($row['gross_profit'])->plus($row['commission'])->plus($row['swap'])->plus($row['fee']);
    }

    private function accounts(int $userId, array $filters): array
    {
        $query = DB::table('trading_accounts')->useWritePdo()->where('user_id', $userId);
        if (isset($filters['account_id'])) {
            $query->where('id', $filters['account_id']);
        }
        if ($filters['source'] !== 'all') {
            $query->where('platform', $filters['source']);
        }
        if (isset($filters['currency'])) {
            $query->where('currency', $filters['currency']);
        }
        if (isset($filters['rule_id'])) {
            $query->whereIn('id', DB::table('copy_rules')->where('user_id', $userId)->where('id', $filters['rule_id'])->select('follower_account_id'));
        }
        $accounts = $query->orderBy('id')->limit(501)->get(['id', 'name', 'platform', 'currency', 'mode', 'economic_snapshot']);
        if ($accounts->count() > 500) {
            throw ValidationException::withMessages(['account_id' => 'Seleziona un conto per un report con oltre 500 conti.']);
        }
        $windows = DB::table('financial_sync_windows')->useWritePdo()->where('user_id', $userId)->whereIn('trading_account_id', $accounts->pluck('id'))
            ->where('from_ms', '<=', $this->end($filters))->where('to_ms', '>=', $this->start($filters))->orderBy('from_ms')->limit(5001)->get();
        $capped = $windows->count() > 5000;
        $windowsByAccount = $windows->take(5000)->groupBy('trading_account_id');
        $latest = DB::table('financial_equity_snapshots')->where('user_id', $userId)->whereIn('trading_account_id', $accounts->pluck('id'))
            ->select('trading_account_id')->selectRaw('MAX(observed_at_ms) as latest_ms')->groupBy('trading_account_id');
        $snapshots = DB::table('financial_equity_snapshots as snapshot')->useWritePdo()->joinSub($latest, 'latest', fn ($join) => $join->on('latest.trading_account_id', '=', 'snapshot.trading_account_id')->on('latest.latest_ms', '=', 'snapshot.observed_at_ms'))
            ->where('snapshot.user_id', $userId)->get(['snapshot.*'])->keyBy('trading_account_id');

        return $accounts->map(function ($account) use ($windowsByAccount, $snapshots, $filters, $capped): array {
            $accountWindows = $windowsByAccount->get($account->id, collect())->filter(fn ($window): bool => $window->source === $account->platform);
            $coverage = [];
            foreach ($accountWindows as $window) {
                $coverage[] = ['from' => CarbonImmutable::createFromTimestampMs((int) $window->from_ms, 'UTC')->toISOString(),
                    'to' => CarbonImmutable::createFromTimestampMs((int) $window->to_ms, 'UTC')->toISOString(), 'complete' => (bool) $window->complete,
                    'reason' => $window->reason, 'updated_at' => CarbonImmutable::parse($window->updated_at, 'UTC')->toISOString()];
            }
            $stored = $snapshots->get($account->id);
            $snapshot = $stored === null ? null : ['balance' => $stored->balance, 'equity' => $stored->equity, 'unrealized_pnl' => $stored->unrealized_pnl,
                'currency' => $stored->currency, 'observed_at' => CarbonImmutable::createFromTimestampMs((int) $stored->observed_at_ms, 'UTC')->toISOString()];
            $current = json_decode($account->economic_snapshot ?? 'null', true);
            if (is_array($current) && ($current['account_id'] ?? null) === (string) $account->id && ($current['currency'] ?? null) === $account->currency
                && in_array($current['source'] ?? null, ['ctrader_broker', 'terminal_broker'], true)) {
                try {
                    $time = FinancialLedger::timestamp($current['observed_at'] ?? null);
                    if ($stored === null || $time > (int) $stored->observed_at_ms) {
                        $snapshot = ['balance' => FinancialLedger::decimal($current['balance'] ?? null), 'equity' => FinancialLedger::decimal($current['equity'] ?? null),
                            'unrealized_pnl' => FinancialLedger::decimal($current['unrealized_pnl'] ?? null), 'currency' => $current['currency'], 'observed_at' => $current['observed_at']];
                    }
                } catch (Throwable) {
                    // Invalid snapshots never become financial amounts.
                }
            }
            if ($snapshot !== null) {
                $time = CarbonImmutable::parse($snapshot['observed_at']);
                $snapshot['stale'] = $time->lt(now()->subSeconds(60)) || $time->gt(now()->addSeconds(5));
            }

            return ['id' => (int) $account->id, 'name' => $account->name, 'platform' => $account->platform, 'currency' => $account->currency, 'mode' => $account->mode,
                'coverage' => $coverage, 'coverage_limited' => $capped,
                'coverage_complete' => ! $capped && $this->covered($accountWindows->sortBy('evidence_version')->all(), $this->start($filters), $this->end($filters)), 'snapshot' => $snapshot];
        })->all();
    }

    private function start(array $filters): int
    {
        return CarbonImmutable::parse($filters['date_from'], 'UTC')->startOfDay()->getTimestampMs();
    }

    /** Later observations replace proof only within their own inclusive interval. */
    private function covered(array $windows, int $from, int $to): bool
    {
        $ranges = [];
        foreach ($windows as $window) {
            $lo = max($from, (int) $window->from_ms);
            $hi = min($to, (int) $window->to_ms);
            if ($lo > $hi) {
                continue;
            }
            if (! $window->complete) {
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

                continue;
            }
            $ranges[] = [$lo, $hi];
            usort($ranges, fn (array $a, array $b): int => $a[0] <=> $b[0]);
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
        }

        return $from <= $to && $ranges !== [] && $ranges[0][0] === $from && $ranges[0][1] === $to;
    }

    private function end(array $filters): int
    {
        return min(CarbonImmutable::parse($filters['date_to'], 'UTC')->addDay()->startOfDay()->getTimestampMs() - 1, now()->getTimestampMs());
    }
}
