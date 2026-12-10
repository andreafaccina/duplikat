<?php

namespace App\Trading\CTrader;

use App\Models\CTraderConnection;
use App\Models\CTraderSymbol;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\FinancialLedger;
use App\Trading\TradingEnvironment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class WorkerFinancialHistory
{
    /** @var array<int,array{id:string,account:int,cursor:int,stage:string,from:int,to:int}> */
    private array $pending = [];

    private int $accountCursor = 0;

    public function __construct(private FinancialLedger $ledger, private FinancialDealMapper $mapper, private TradingEnvironment $environments) {}

    /** One nonblocking read OR one <=200-row commit per turn, after copy events have priority. */
    public function tick(CTraderConnection $connection, AsyncDemoClientContract $client, string $token, string $owner): void
    {
        if (! config('ctrader.financial_auto_enabled', true)) {
            return;
        }
        $result = $client->takeRead();
        if (isset($this->pending[$connection->id])) {
            if ($result === null) {
                return;
            }
            $work = $this->pending[$connection->id];
            unset($this->pending[$connection->id]);
            if ($result['id'] !== $work['id']) {
                return;
            }
            DB::transaction(function () use ($connection, $token, $owner, $work, $result): void {
                $current = $this->fence($connection, $token, $owner);
                $account = TradingAccount::where('user_id', $current->user_id)->where('ctrader_connection_id', $current->id)->find($work['account']);
                $cursor = DB::table('ctrader_financial_cursors')->where('id', $work['cursor'])->lockForUpdate()->first();
                if (! $account || ! $this->environments->accountAllowed($account, $current->environment ?? 'demo') || ! $cursor || (int) $cursor->ctrader_connection_id !== $current->id
                    || $cursor->stage !== $work['stage']) {
                    return;
                }
                if ($result['error'] !== null) {
                    $this->fail($account, $cursor, 'financial_read_unavailable');

                    return;
                }
                $this->consume($account, $cursor, $work, $result['response']);
            }, 3);

            return;
        }
        $selection = DB::transaction(function () use ($connection, $token, $owner): ?array {
            $current = $this->fence($connection, $token, $owner);
            $accounts = TradingAccount::query()->leftJoin('ctrader_financial_cursors as financial_cursor', 'financial_cursor.trading_account_id', '=', 'trading_accounts.id')
                ->where('trading_accounts.user_id', $current->user_id)->where('trading_accounts.ctrader_connection_id', $current->id)
                ->where('trading_accounts.mode', 'ctrader_'.($current->environment ?? 'demo'))->where('trading_accounts.status', 'active')
                ->where(fn ($query) => $query->whereNull('financial_cursor.next_attempt_at')->orWhere('financial_cursor.next_attempt_at', '<=', now()))
                ->orderBy('trading_accounts.id')->limit(100)->get(['trading_accounts.*']);
            $ordered = $accounts->filter(fn ($account) => $account->id > $this->accountCursor)->concat($accounts->filter(fn ($account) => $account->id <= $this->accountCursor));
            foreach ($ordered as $account) {
                $this->accountCursor = $account->id;
                $cursor = DB::table('ctrader_financial_cursors')->where('trading_account_id', $account->id)->lockForUpdate()->first();
                if ($cursor && $cursor->next_attempt_at && CarbonImmutable::parse($cursor->next_attempt_at)->isFuture()) {
                    continue;
                }
                if (! $cursor) {
                    $from = now('UTC')->subDays(max(1, min(3650, (int) config('financial.history_days', 366))))->startOfDay()->getTimestampMs();
                    DB::table('ctrader_financial_cursors')->insert(['trading_account_id' => $account->id, 'ctrader_connection_id' => $current->id,
                        'from_ms' => $from, 'to_ms' => min($from + 86400000, now()->subMinute()->getTimestampMs()), 'stage' => 'trader', 'windows' => '[]',
                        'context' => '{}', 'complete' => true, 'reason' => 'complete', 'rescan_at' => now()->addDay(), 'updated_at' => now()]);
                    $cursor = DB::table('ctrader_financial_cursors')->where('trading_account_id', $account->id)->first();
                }
                $windows = json_decode($cursor->windows, true, 64, JSON_THROW_ON_ERROR);
                [$from,$to] = $windows[0] ?? [(int) $cursor->from_ms, (int) $cursor->to_ms];
                [$type,$expected] = match ($cursor->stage) {
                    'trader' => [2121, 2122],'assets' => [2112, 2113],'deals' => [2133, 2134],'cashflow' => [2143, 2144],default => throw new RuntimeException('financial_cursor_invalid')
                };
                $payload = ['ctidTraderAccountId' => (int) $account->broker_account_id];
                if (in_array($type, [2133, 2143], true)) {
                    $payload += ['fromTimestamp' => $from, 'toTimestamp' => $to];
                }
                if ($type === 2133) {
                    $payload['maxRows'] = 200;
                }

                return ['type' => $type, 'payload' => $payload, 'expected' => $expected, 'account' => $account->id, 'cursor' => $cursor->id, 'stage' => $cursor->stage, 'from' => $from, 'to' => $to];
            }

            return null;
        }, 3);
        if ($selection !== null && ($id = $client->beginRead($selection['type'], $selection['payload'], $selection['expected'])) !== null) {
            $this->pending[$connection->id] = ['id' => $id, ...array_intersect_key($selection, array_flip(['account', 'cursor', 'stage', 'from', 'to']))];
        }
    }

    public function reset(int $connectionId): void
    {
        unset($this->pending[$connectionId]);
    }

    private function consume(TradingAccount $account, object $cursor, array $work, array $response): void
    {
        if ($this->mapper->identifier($response['ctidTraderAccountId'] ?? null) !== (string) $account->broker_account_id) {
            $this->fail($account, $cursor, 'financial_history_account_mismatch');

            return;
        }
        if ($cursor->stage === 'trader') {
            $trader = $response['trader'] ?? [];
            $deposit = $this->mapper->identifier($trader['depositAssetId'] ?? null);
            if (! $deposit || $this->mapper->identifier($trader['ctidTraderAccountId'] ?? null) !== (string) $account->broker_account_id) {
                $this->fail($account, $cursor, 'financial_currency_unverified');

                return;
            }
            $this->save($cursor, ['stage' => 'assets', 'context' => json_encode(['deposit' => $deposit], JSON_THROW_ON_ERROR)]);

            return;
        }
        if ($cursor->stage === 'assets') {
            $context = json_decode($cursor->context ?? '{}', true, 64, JSON_THROW_ON_ERROR);
            $matches = [];
            $assets = $response['asset'] ?? [];
            if (! is_array($assets) || count($assets) > 10000) {
                $this->fail($account, $cursor, 'financial_currency_unverified');

                return;
            }
            foreach ($assets as $asset) {
                if (is_array($asset) && $this->mapper->identifier($asset['assetId'] ?? null) === ($context['deposit'] ?? null)) {
                    $matches[] = $asset['name'] ?? null;
                }
            }
            if ($matches !== [$account->currency]) {
                $this->fail($account, $cursor, 'financial_currency_unverified');

                return;
            }
            $this->save($cursor, ['stage' => 'deals', 'context' => json_encode([...$context, 'currency' => $account->currency], JSON_THROW_ON_ERROR),
                'windows' => json_encode([[(int) $cursor->from_ms, (int) $cursor->to_ms]], JSON_THROW_ON_ERROR)]);

            return;
        }
        $context = json_decode($cursor->context ?? '{}', true, 64, JSON_THROW_ON_ERROR);
        if (($context['currency'] ?? null) !== $account->currency) {
            $this->fail($account, $cursor, 'financial_currency_unverified');

            return;
        }
        $windows = json_decode($cursor->windows, true, 64, JSON_THROW_ON_ERROR);
        array_shift($windows);
        $isDeals = $cursor->stage === 'deals';
        $raw = $response[$isDeals ? 'deal' : 'depositWithdraw'] ?? [];
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) > ($isDeals ? 200 : 2000) || ($isDeals && ! is_bool($response['hasMore'] ?? null))) {
            $this->fail($account, $cursor, 'financial_response_invalid');

            return;
        }
        $saturated = $isDeals ? $response['hasMore'] : count($raw) > 200;
        $complete = (bool) $cursor->complete;
        $reason = $cursor->reason;
        if ($saturated) {
            if ($work['from'] === $work['to'] || count($windows) > 60) {
                $complete = false;
                $reason = 'financial_history_saturated';
            } else {
                $mid = $work['from'] + intdiv($work['to'] - $work['from'], 2);
                array_unshift($windows, [$mid + 1, $work['to']]);
                array_unshift($windows, [$work['from'], $mid]);
            }
        }
        $symbolIds = $isDeals ? array_values(array_unique(array_filter(array_map(fn ($item) => is_array($item) ? $this->mapper->identifier($item['symbolId'] ?? null) : null, $raw)))) : [];
        $symbols = $symbolIds === [] ? [] : CTraderSymbol::where('trading_account_id', $account->id)->whereIn('broker_symbol_id', $symbolIds)->pluck('name', 'broker_symbol_id')->all();
        $rows = [];
        foreach (array_slice($raw, 0, 200) as $item) {
            if (! is_array($item) || ($time = $this->mapper->timestamp($item[$isDeals ? 'executionTimestamp' : 'changeBalanceTimestamp'] ?? null)) === null
                || $time < $work['from'] || $time > $work['to']) {
                $complete = false;
                $reason = 'financial_row_outside_window';

                continue;
            }
            $mapped = $isDeals ? $this->mapper->deal($item, $account->currency, $symbols[(string) ($item['symbolId'] ?? '')] ?? null) : $this->mapper->cashflow($item, $account->currency);
            if (! $mapped['complete']) {
                $complete = false;
                $reason = $mapped['reason'];
            }
            if ($mapped['row'] !== null) {
                $rows[] = $mapped['row'];
            }
        }
        $counts = $this->ledger->ingest($account, 'ctrader', $rows);
        if ($counts['conflicts'] > 0) {
            $complete = false;
            $reason = 'financial_history_conflict';
        }
        if ($windows !== []) {
            $this->save($cursor, ['windows' => json_encode($windows, JSON_THROW_ON_ERROR), 'complete' => $complete, 'reason' => $reason]);

            return;
        }
        if ($isDeals) {
            $this->save($cursor, ['stage' => 'cashflow', 'windows' => json_encode([[(int) $cursor->from_ms, (int) $cursor->to_ms]], JSON_THROW_ON_ERROR), 'complete' => $complete, 'reason' => $reason]);

            return;
        }
        $this->ledger->coverage($account, 'ctrader', $this->iso((int) $cursor->from_ms), $this->iso((int) $cursor->to_ms), $complete, $reason);
        $cutoff = now()->subMinute()->getTimestampMs();
        $from = (int) $cursor->to_ms + 1;
        $rescan = $cursor->rescan_at;
        if ($rescan !== null && CarbonImmutable::parse($rescan)->isPast()) {
            $from = now('UTC')->subDays(max(1, min(3650, (int) config('financial.history_days', 366))))->startOfDay()->getTimestampMs();
            $rescan = now()->addDay();
        } elseif ($from >= $cutoff) {
            $from = max(0, $cutoff - 86400000);
        }
        $this->save($cursor, ['from_ms' => $from, 'to_ms' => min($from + 86400000, $cutoff), 'stage' => 'trader', 'windows' => '[]', 'context' => '{}',
            'complete' => true, 'reason' => 'complete', 'next_attempt_at' => $from >= $cutoff - 86400000 ? now()->addMinute() : null, 'rescan_at' => $rescan]);
    }

    private function fail(TradingAccount $account, object $cursor, string $reason): void
    {
        $this->ledger->coverage($account, 'ctrader', $this->iso((int) $cursor->from_ms), $this->iso((int) $cursor->to_ms), false, $reason);
        $this->save($cursor, ['stage' => 'trader', 'windows' => '[]', 'context' => '{}', 'complete' => true, 'reason' => 'complete', 'next_attempt_at' => now()->addSeconds(30)]);
    }

    private function save(object $cursor, array $changes): void
    {
        DB::table('ctrader_financial_cursors')->where('id', $cursor->id)->update([...$changes, 'updated_at' => now()]);
    }

    private function fence(CTraderConnection $expected, string $token, string $owner): CTraderConnection
    {
        User::whereKey($expected->user_id)->lockForUpdate()->firstOrFail();
        $current = CTraderConnection::whereKey($expected->id)->lockForUpdate()->firstOrFail();
        if ((int) $current->user_id !== (int) $expected->user_id || $current->status === 'revoked' || $current->lease_owner !== $owner
            || ! $current->lease_expires_at?->isFuture() || ! hash_equals(hash('sha256',$token),hash('sha256',(string) $current->access_token))
            || ! $this->environments->enabled($current->environment ?? 'demo') || ($current->environment ?? 'demo') !== ($expected->environment ?? 'demo')) {
            throw new RuntimeException('ctrader_worker_lease_lost');
        }

        return $current;
    }

    private function iso(int $time): string
    {
        return CarbonImmutable::createFromTimestampMs($time,'UTC')->format('Y-m-d\TH:i:s.v\Z');
    }
}
