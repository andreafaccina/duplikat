<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

class ExecutionReports
{
    public const int ExportLimit = 10000;

    public const array Columns = ['id', 'source', 'occurred_at', 'rule_id', 'action', 'status', 'master_name', 'follower_name',
        'source_symbol', 'target_symbol', 'side', 'volume', 'volume_unit'];

    /** @return list<string> */
    public static function statuses(string $source): array
    {
        return match ($source) {
            'paper' => ['pending', 'simulated', 'rejected', 'failed'],
            'terminals' => ['queued', 'dispatched', 'unknown', 'filled', 'rejected', 'retry_requested', 'superseded'],
            'ctrader' => ['prepared', 'submitting', 'submitted', 'accepted', 'partially_filled', 'unknown', 'filled', 'rejected', 'retry_requested', 'superseded'],
            'netting' => ['queued', 'dispatched', 'unknown', 'filled', 'rejected', 'cancelled'],
            default => [],
        };
    }

    /**
     * @param  array{source: string, date_from: string, date_to: string, status: ?string, account_id?: int, rule_id?: int, source_symbol?: string}  $filters
     * @return array<string, mixed>
     */
    public function page(int $userId, array $filters, ?Cursor $cursor): array
    {
        $page = $this->query($userId, $filters)->cursorPaginate(50, ['*'], 'cursor', $cursor);

        return [
            'data' => $page->getCollection()->map(fn (stdClass $row): array => $this->row($row, $filters['source']))->all(),
            'next_cursor' => $page->nextCursor()?->encode(),
            'filters' => $filters,
            'statuses' => self::statuses($filters['source']),
            'export_limit' => self::ExportLimit,
        ];
    }

    /**
     * @param  array{source: string, date_from: string, date_to: string, status: ?string, account_id?: int, rule_id?: int, source_symbol?: string}  $filters
     * @return list<array<string, int|string|null>>
     */
    public function export(int $userId, array $filters): array
    {
        $rows = $this->query($userId, $filters)->limit(self::ExportLimit + 1)->get();
        if ($rows->count() > self::ExportLimit) {
            throw ValidationException::withMessages(['export' => 'Il report supera 10.000 righe. Riduci il periodo o filtra per stato prima di esportare.']);
        }

        return $rows->map(fn (stdClass $row): array => $this->row($row, $filters['source']))->all();
    }

    public static function csvCell(int|string|null $value): int|string
    {
        if ($value === null) {
            return '';
        }
        if (is_string($value) && (preg_match('/\A[\p{Z}\x00-\x20\x{FEFF}]*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]/u', $value) === 1
            || preg_match('/\A[\p{Z}\x00-\x20\x{FEFF}]*[\t\r\n]/u', $value) === 1)) {
            return "\t".$value;
        }

        return $value;
    }

    public function watermark(string $source): int
    {
        return (int) DB::table($this->table($source))->useWritePdo()->max('id');
    }

    /**
     * @param  array{source: string, date_from: string, date_to: string, status: ?string, account_id?: int, rule_id?: int, source_symbol?: string}  $filters
     * @return Generator<int, list<array<string, int|string|null>>>
     */
    public function chunks(int $userId, array $filters, int $watermark, int $size = 500): Generator
    {
        $lastTime = null;
        $lastId = null;
        do {
            $query = $this->query($userId, $filters)->useWritePdo()->where('ledger.id', '<=', $watermark);
            if ($lastTime !== null) {
                $query->where(function (Builder $after) use ($lastTime, $lastId): void {
                    $after->where('ledger.created_at', '<', $lastTime)->orWhere(function (Builder $sameTime) use ($lastTime, $lastId): void {
                        $sameTime->where('ledger.created_at', $lastTime)->where('ledger.id', '<', $lastId);
                    });
                });
            }
            $rows = $query->limit(max(1, min(500, $size)))->get();
            if ($rows->isEmpty()) {
                return;
            }
            $lastTime = $rows->last()->occurred_at;
            $lastId = $rows->last()->id;
            yield $rows->map(fn (stdClass $row): array => $this->row($row, $filters['source']))->all();
        } while ($rows->count() === max(1, min(500, $size)));
    }

    private function table(string $source): string
    {
        return match ($source) {
            'paper' => 'copy_executions', 'terminals' => 'terminal_commands', 'ctrader' => 'ctrader_commands', 'netting' => 'terminal_netting_commands',
        };
    }

    /** @param array{source: string, date_from: string, date_to: string, status: ?string, account_id?: int, rule_id?: int, source_symbol?: string} $filters */
    private function query(int $userId, array $filters): Builder
    {
        $source = $filters['source'];
        $table = $this->table($source);
        $query = DB::table($table.' as ledger')->where('ledger.user_id', $userId);
        if ($source === 'paper') {
            $query->join('trade_events as event', 'event.id', '=', 'ledger.trade_event_id')
                ->join('copy_rules as rule', 'rule.id', '=', 'ledger.copy_rule_id')
                ->where('event.user_id', $userId)->whereColumn('event.master_account_id', 'rule.master_account_id')
                ->whereIn('event.kind', ['open', 'close'])
                ->select('event.kind as action', 'event.symbol as source_symbol', 'event.symbol as target_symbol', 'event.side as side', 'ledger.volume_micros as raw_volume');
        } else {
            $terminal = in_array($source, ['terminals', 'netting'], true);
            $copyTable = $terminal ? 'terminal_copies' : 'ctrader_copies';
            $copyKey = $terminal ? 'ledger.terminal_copy_id' : 'ledger.ctrader_copy_id';
            $query->join($copyTable.' as copy', 'copy.id', '=', $copyKey)
                ->join('copy_rules as rule', 'rule.id', '=', 'copy.copy_rule_id')
                ->where('copy.user_id', $userId)->whereIn('ledger.kind', $source === 'ctrader' ? ['open', 'close', 'amend', 'pending_amend', 'pending_cancel'] : ($source === 'netting' ? ['open', 'close'] : ['open', 'close', 'amend']))
                ->select('ledger.kind as action', 'copy.symbol as source_symbol')
                ->selectRaw('COALESCE(copy.target_symbol, copy.symbol) as target_symbol');
            if ($terminal) {
                $query->addSelect('copy.side as side', 'ledger.requested_volume_micros as raw_volume');
            } else {
                $query->selectRaw("CASE copy.source_side WHEN 1 THEN 'buy' WHEN 2 THEN 'sell' ELSE NULL END as side")
                    ->addSelect('ledger.requested_volume as raw_volume');
            }
        }
        $query->join('trading_accounts as master', 'master.id', '=', 'rule.master_account_id')
            ->join('trading_accounts as follower', 'follower.id', '=', 'rule.follower_account_id')
            ->where('rule.user_id', $userId)->where('master.user_id', $userId)->where('follower.user_id', $userId)
            ->where('ledger.created_at', '>=', $filters['date_from'].' 00:00:00')
            ->where('ledger.created_at', '<', CarbonImmutable::parse($filters['date_to'], 'UTC')->addDay()->toDateString().' 00:00:00')
            ->addSelect('ledger.id as id', 'ledger.created_at as occurred_at', 'rule.id as rule_id', 'ledger.status as status', 'master.name as master_name', 'follower.name as follower_name')
            ->orderByDesc('occurred_at')->orderByDesc('id');
        if ($filters['status'] !== null) {
            $query->where('ledger.status', $filters['status']);
        }
        if (isset($filters['account_id'])) {
            $query->where(function (Builder $account) use ($filters): void {
                $account->where('rule.master_account_id', $filters['account_id'])->orWhere('rule.follower_account_id', $filters['account_id']);
            });
        }
        if (isset($filters['rule_id'])) {
            $query->where('rule.id', $filters['rule_id']);
        }
        if (isset($filters['source_symbol'])) {
            $query->where($source === 'paper' ? 'event.symbol' : 'copy.symbol', $filters['source_symbol']);
        }

        return $query;
    }

    /** @return array<string, int|string|null> */
    private function row(stdClass $row, string $source): array
    {
        $volume = $row->raw_volume;
        if (in_array($row->action, ['amend', 'pending_cancel'], true) || $volume === null
            || (($source === 'paper' || $row->action === 'pending_amend') && (string) $volume === '0')) {
            $volume = null;
        } else {
            $volume = (string) BigDecimal::ofUnscaledValue((string) $volume, $source === 'ctrader' ? 2 : 6);
        }

        return [
            'id' => (int) $row->id,
            'source' => $source,
            'occurred_at' => CarbonImmutable::parse($row->occurred_at, 'UTC')->toIso8601String(),
            'rule_id' => (int) $row->rule_id,
            'action' => $row->action,
            'status' => $row->status,
            'master_name' => $row->master_name,
            'follower_name' => $row->follower_name,
            'source_symbol' => $row->source_symbol,
            'target_symbol' => $row->target_symbol,
            'side' => in_array($row->side, ['buy', 'sell'], true) ? $row->side : null,
            'volume' => $volume,
            'volume_unit' => $source === 'ctrader' ? 'broker_units' : 'lots',
        ];
    }
}
