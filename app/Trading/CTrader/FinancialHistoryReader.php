<?php

namespace App\Trading\CTrader;

use Closure;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use RuntimeException;

class FinancialHistoryReader
{
    public function __construct(private FinancialDealMapper $mapper) {}

    /**
     * Inclusive millisecond windows are split when truncated; no timestamp-only cursor can skip tied executions.
     * Every historical request is fenced and spaced by 250ms (below the documented 5 requests/second/connection).
     *
     * @param  array<string,string>  $symbols
     * @param  Closure():void  $fence
     * @return array{deals:list<array>,complete:bool,reason:string,requests:int,issues:list<string>}
     */
    public function read(DemoClientContract $client, string $brokerId, int $fromMs, int $toMs, string $currency, array $symbols, Closure $fence,
        int $maxRequests = 20, int $maxRows = 200): array
    {
        if ($this->mapper->identifier($brokerId) === null || $fromMs < 0 || $toMs < $fromMs || $toMs > FinancialDealMapper::MAX_TIMESTAMP
            || $toMs - $fromMs > 31 * 86400000 || $maxRequests < 1 || $maxRequests > 20 || $maxRows < 1 || $maxRows > 200) {
            throw new InvalidArgumentException('financial_history_bounds_invalid');
        }
        $requests = 0;
        $deals = [];
        $issues = [];
        $request = function (int $type, int $expected, int $from, int $to) use ($client, $brokerId, $fence, $maxRows, &$requests): array {
            if ($requests > 0) {
                Sleep::for(250)->milliseconds();
            }
            $fence();
            $payload = ['ctidTraderAccountId' => (int) $brokerId, 'fromTimestamp' => $from, 'toTimestamp' => $to];
            if ($type === 2133) {
                $payload['maxRows'] = $maxRows;
            }
            $requests++;
            $response = $client->request($type, $payload, $expected);
            if ($this->mapper->identifier($response['ctidTraderAccountId'] ?? null) !== $brokerId) {
                throw new RuntimeException('financial_history_account_mismatch');
            }

            return $response;
        };
        $append = function (array $mapped) use (&$deals, &$issues): void {
            if (! $mapped['complete']) {
                $issues[] = $mapped['reason'];
            }
            if ($mapped['row'] !== null) {
                $deals[] = $mapped['row'];
            }
        };
        $windows = [[$fromMs, $toMs]];
        while ($windows !== []) {
            if ($requests >= $maxRequests || count($deals) >= 5000) {
                $issues[] = 'financial_history_request_or_row_limit';
                break;
            }
            [$from,$to] = array_shift($windows);
            $response = $request(2133, 2134, $from, $to);
            $rows = $response['deal'] ?? [];
            if (! is_bool($response['hasMore'] ?? null) || ! is_array($rows) || ! array_is_list($rows) || count($rows) > $maxRows) {
                throw new RuntimeException('financial_history_deal_response_invalid');
            }
            foreach ($rows as $raw) {
                if (! is_array($raw)) {
                    throw new RuntimeException('financial_history_deal_response_invalid');
                }
                $time = $this->mapper->timestamp($raw['executionTimestamp'] ?? null);
                if ($time === null || $time < $from || $time > $to) {
                    $issues[] = 'financial_history_deal_outside_window';

                    continue;
                }
                $append($this->mapper->deal($raw, $currency, $symbols[(string) ($raw['symbolId'] ?? '')] ?? null));
            }
            if ($response['hasMore']) {
                if ($from === $to) {
                    $issues[] = 'financial_history_millisecond_saturated';

                    continue;
                }
                $mid = $from + intdiv($to - $from, 2);
                array_unshift($windows, [$mid + 1, $to]);
                array_unshift($windows, [$from, $mid]);
            }
        }
        for ($from = $fromMs; $from <= $toMs;) {
            if ($requests >= $maxRequests || count($deals) >= 5000) {
                $issues[] = 'financial_history_request_or_row_limit';
                break;
            }
            $to = min($toMs, $from + 604800000);
            $response = $request(2143, 2144, $from, $to);
            $rows = $response['depositWithdraw'] ?? [];
            if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 2000) {
                throw new RuntimeException('financial_history_cashflow_response_invalid');
            }
            foreach ($rows as $raw) {
                if (! is_array($raw)) {
                    throw new RuntimeException('financial_history_cashflow_response_invalid');
                }
                $time = $this->mapper->timestamp($raw['changeBalanceTimestamp'] ?? null);
                if ($time === null || $time < $from || $time > $to) {
                    $issues[] = 'financial_history_cashflow_outside_window';

                    continue;
                }
                if (count($deals) >= 5000) {
                    $issues[] = 'financial_history_request_or_row_limit';
                    break;
                }
                $append($this->mapper->cashflow($raw, $currency));
            }
            $from = $to + 1;
        }
        $issues = array_values(array_unique($issues));

        return ['deals' => $deals, 'complete' => $issues === [], 'reason' => $issues[0] ?? 'complete', 'requests' => $requests, 'issues' => $issues];
    }
}
