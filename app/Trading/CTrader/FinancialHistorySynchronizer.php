<?php

namespace App\Trading\CTrader;

use App\Models\CTraderConnection;
use App\Models\CTraderSymbol;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\CTraderOAuth;
use App\Services\FinancialLedger;
use App\Trading\TradingEnvironment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class FinancialHistorySynchronizer
{
    public function __construct(private CTraderOAuth $oauth, private DemoClientFactory $clients, private ConnectionLease $leases,
        private FinancialHistoryReader $reader, private FinancialDealMapper $mapper, private FinancialLedger $ledger) {}

    /**
     * Manual, bounded import outside the copying path. A copier already holding this OAuth connection wins the lease.
     * No partial import survives lost ownership, revoked authorization or an account/currency change during I/O.
     *
     * @return array{account_id:int,from:string,to:string,requests:int,observed:int,inserted:int,replayed:int,revised:int,conflicts:int,complete:bool,reason:string}
     */
    public function sync(TradingAccount $account, int $fromMs, int $toMs, int $maxRequests = 20): array
    {
        if ($account->platform !== 'ctrader' || ! app(TradingEnvironment::class)->accountAllowed($account) || ! $account->ctrader_connection_id
            || $this->mapper->identifier($account->broker_account_id) === null || preg_match('/^[A-Z]{3}$/D', $account->currency) !== 1
            || $fromMs < 0 || $toMs < $fromMs || $toMs > min(FinancialDealMapper::MAX_TIMESTAMP, now()->addMinutes(5)->getTimestampMs())
            || $toMs - $fromMs > 31 * 86400000 || $maxRequests < 1 || $maxRequests > 20) {
            throw new InvalidArgumentException('financial_history_bounds_invalid');
        }
        if (! $this->oauth->configured()) {
            throw new RuntimeException('financial_history_not_configured');
        }
        $connection = CTraderConnection::where('user_id', $account->user_id)->find($account->ctrader_connection_id);
        if (! $connection) {
            throw new RuntimeException('financial_history_connection_unavailable');
        }
        if (! app(TradingEnvironment::class)->accountAllowed($account, $connection->environment ?? 'demo')) {
            throw new RuntimeException('financial_history_connection_unavailable');
        }
        $connectionId = (int) $connection->id;
        $owner = (string) Str::uuid();
        $seconds = max(120, ($maxRequests + 4) * max(1, min(30, (int) config('ctrader.request_timeout_seconds', 10))) + 30);
        $lock = Cache::lock('financial:ctrader:'.$connectionId, $seconds);
        if (! $lock->get()) {
            throw new RuntimeException('financial_history_busy');
        }
        $leased = false;
        $client = null;
        try {
            if (! $this->leases->acquire($connectionId, $owner)) {
                throw new RuntimeException('financial_history_busy');
            }
            $leased = true;
            $token = $this->oauth->accessToken($connection);
            $tokenHash = hash('sha256', $token);
            $fence = function () use ($account, $connectionId, $owner, $tokenHash): void {
                $this->leases->renew($connectionId, $owner);
                DB::transaction(fn () => $this->lockedAccount($account, $connectionId, $owner, $tokenHash), 3);
            };
            $fence();
            $client = ($connection->environment ?? 'demo') === 'demo' ? $this->clients->make() : $this->clients->makeEnvironment('live');
            $client->connect();
            $identity = ['ctidTraderAccountId' => (int) $account->broker_account_id];
            $fence();
            $this->assertAccount($account, $client->request(2102, [...$identity, 'accessToken' => $token], 2103));
            $fence();
            $traderResponse = $client->request(2121, $identity, 2122);
            $this->assertAccount($account, $traderResponse);
            $trader = $traderResponse['trader'] ?? null;
            if (! is_array($trader)) {
                throw new RuntimeException('financial_history_currency_unavailable');
            }
            $this->assertAccount($account, $trader);
            $fence();
            $assets = $client->request(2112, $identity, 2113);
            $this->assertAccount($account, $assets);
            $this->assertCurrency($account, $trader, $assets);
            $symbols = CTraderSymbol::where('trading_account_id', $account->id)->limit(10000)->pluck('name', 'broker_symbol_id')->all();
            $history = $this->reader->read($client, (string) $account->broker_account_id, $fromMs, $toMs, $account->currency, $symbols, $fence, $maxRequests);
            $fence();
            $from = $this->iso($fromMs);
            $to = $this->iso($toMs);

            return DB::transaction(function () use ($account, $connectionId, $owner, $tokenHash, $history, $from, $to): array {
                $current = $this->lockedAccount($account, $connectionId, $owner, $tokenHash);
                $counts = ['inserted' => 0, 'replayed' => 0, 'revised' => 0, 'conflicts' => 0];
                foreach (array_chunk($history['deals'], 200) as $batch) {
                    $result = $this->ledger->ingest($current, 'ctrader', $batch);
                    foreach ($counts as $key => $value) {
                        $counts[$key] += $result[$key];
                    }
                }
                $complete = $history['complete'] && $counts['conflicts'] === 0;
                $reason = $counts['conflicts'] > 0 ? 'financial_history_conflict' : $history['reason'];
                $this->ledger->coverage($current, 'ctrader', $from, $to, $complete, $reason);

                return ['account_id' => (int) $current->id, 'from' => $from, 'to' => $to, 'requests' => $history['requests'], 'observed' => count($history['deals']),
                    ...$counts, 'complete' => $complete, 'reason' => $reason];
            }, 3);
        } finally {
            try {
                $client?->close();
            } finally {
                try {
                    if ($leased) {
                        $this->leases->release($connectionId, $owner);
                    }
                } finally {
                    $lock->release();
                }
            }
        }
    }

    private function lockedAccount(TradingAccount $expected, int $connectionId, string $owner, string $tokenHash): TradingAccount
    {
        User::whereKey($expected->user_id)->lockForUpdate()->firstOrFail();
        $connection = CTraderConnection::where('user_id', $expected->user_id)->whereKey($connectionId)->lockForUpdate()->first();
        $current = TradingAccount::where('user_id', $expected->user_id)->whereKey($expected->id)->lockForUpdate()->first();
        if (! $connection || $connection->status === 'revoked' || $connection->lease_owner !== $owner || ! $connection->lease_expires_at?->isFuture()
            || ! is_string($connection->access_token) || ! hash_equals($tokenHash, hash('sha256', $connection->access_token))
            || ! $current || $current->platform !== 'ctrader' || ! app(TradingEnvironment::class)->accountAllowed($current, $connection->environment ?? 'demo')
            || (int) $current->ctrader_connection_id !== $connectionId || (string) $current->broker_account_id !== (string) $expected->broker_account_id
            || $current->currency !== $expected->currency) {
            throw new RuntimeException('financial_history_ownership_changed');
        }

        return $current;
    }

    private function assertAccount(TradingAccount $account, array $response): void
    {
        if ($this->mapper->identifier($response['ctidTraderAccountId'] ?? null) !== (string) $account->broker_account_id) {
            throw new RuntimeException('financial_history_account_mismatch');
        }
    }

    private function assertCurrency(TradingAccount $account, array $trader, array $assets): void
    {
        $deposit = $this->mapper->identifier($trader['depositAssetId'] ?? null);
        $rows = $assets['asset'] ?? null;
        if (! $deposit || ! is_array($rows) || ! array_is_list($rows) || count($rows) > 10000) {
            throw new RuntimeException('financial_history_currency_unavailable');
        }
        $matches = [];
        foreach ($rows as $asset) {
            if (! is_array($asset)) {
                throw new RuntimeException('financial_history_currency_unavailable');
            }
            if ($this->mapper->identifier($asset['assetId'] ?? null) === $deposit) {
                $matches[] = $asset['name'] ?? null;
            }
        }
        if (count($matches) !== 1 || $matches[0] !== $account->currency) {
            throw new RuntimeException('financial_history_currency_unavailable');
        }
    }

    private function iso(int $timestamp): string
    {
        return CarbonImmutable::createFromTimestampMs($timestamp, 'UTC')->format('Y-m-d\TH:i:s.v\Z');
    }
}
