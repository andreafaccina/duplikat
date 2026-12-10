<?php

namespace App\Services;

use App\Models\AuditEntry;
use App\Models\CTraderConnection;
use App\Models\CTraderSymbol;
use App\Models\TradingAccount;
use App\Models\User;
use App\Trading\CTrader\ConnectionLease;
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\DemoClientFactory;
use App\Trading\CTrader\ProtocolException;
use App\Trading\TradingEnvironment;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class CTraderOAuth
{
    public function __construct(private DemoClientFactory $clients) {}

    public function configured(): bool
    {
        return filled(config('ctrader.client_id')) && filled(config('ctrader.client_secret')) && filled(config('ctrader.redirect_uri'));
    }

    public function authorizationUrl(Request $request): string
    {
        $this->requireConfiguration();
        $environment = $request->input('environment', 'demo');
        abort_unless(is_string($environment) && app(TradingEnvironment::class)->enabled($environment), 422, 'Ambiente cTrader disabilitato.');
        $state = Str::random(64);
        $request->session()->put('ctrader.oauth_state', $state);
        Cache::put('ctrader:oauth:'.hash('sha256', $state), [
            'user_id' => $request->user()->id,
            'session' => hash('sha256', $request->session()->getId()),
            'environment' => $environment,
        ], now()->addMinutes(10));

        return 'https://id.ctrader.com/my/settings/openapi/grantingaccess/?'.http_build_query([
            'client_id' => config('ctrader.client_id'),
            'redirect_uri' => config('ctrader.redirect_uri'),
            'scope' => 'trading',
            'product' => 'web',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function complete(Request $request): CTraderConnection
    {
        $this->requireConfiguration();
        $state = (string) $request->query('state', '');
        $expected = (string) $request->session()->get('ctrader.oauth_state', '');
        abort_unless(strlen($state) === 64 && $expected !== '' && hash_equals($expected, $state), 403, 'Autorizzazione cTrader non valida o scaduta.');
        $key = 'ctrader:oauth:'.hash('sha256', $state);
        try {
            $claim = Cache::lock($key.':consume', 10)->block(2, function () use ($key): ?array {
                $claim = Cache::get($key);
                Cache::forget($key);

                return is_array($claim) ? $claim : null;
            });
        } catch (LockTimeoutException) {
            abort(409, 'Autorizzazione cTrader già in elaborazione.');
        }
        $request->session()->forget('ctrader.oauth_state');
        abort_unless($claim && $claim['user_id'] === $request->user()->id && hash_equals($claim['session'], hash('sha256', $request->session()->getId())), 403, 'Autorizzazione cTrader non valida o scaduta.');
        $input = $request->validate(['code' => 'required|string|max:2048']);
        $token = $this->tokenRequest(['grant_type' => 'authorization_code', 'code' => $input['code'], 'redirect_uri' => config('ctrader.redirect_uri')]);

        $environment = $claim['environment'] ?? 'demo';
        abort_unless(app(TradingEnvironment::class)->enabled($environment), 422, 'Ambiente cTrader disabilitato.');

        return DB::transaction(function () use ($request, $token, $environment): CTraderConnection {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $connection = CTraderConnection::firstOrNew(['user_id' => $request->user()->id, 'environment' => $environment]);
            $connection->fill([
                ...$token,
                'status' => 'disconnected',
                'last_error' => null,
                'lease_owner' => null,
                'lease_expires_at' => null,
                'maintenance_state' => null, 'maintenance_id' => null, 'maintenance_error' => null,
            ])->save();
            foreach (CTraderConnection::where('user_id', $connection->user_id)->whereKeyNot($connection->id)->where('status', '!=', 'revoked')->lockForUpdate()->get() as $other) {
                $other->forceFill([...$token, 'lease_owner' => null, 'lease_expires_at' => null, 'status' => 'disconnected',
                    'maintenance_state' => 'requested', 'maintenance_id' => (string) Str::uuid(), 'maintenance_requested_at' => now(), 'maintenance_error' => null])->save();
            }
            AuditEntry::create(['user_id' => $connection->user_id, 'action' => 'ctrader.authorized', 'context' => ['connection_id' => $connection->id]]);

            return $connection;
        }, 3);
    }

    public function accessToken(CTraderConnection $connection): string
    {
        $this->requireConfiguration();
        $connection->refresh();
        if ($connection->status === 'revoked' || ! $connection->access_token || ! $connection->refresh_token) {
            $this->invalid('Collegamento cTrader da autorizzare.');
        }
        if ($connection->expires_at?->isAfter(now()->addSeconds(60))) {
            return $connection->access_token;
        }

        try {
            return Cache::lock('ctrader:refresh:'.$connection->user_id, 45)->block(5, function () use ($connection): string {
                $connection->refresh();
                if ($connection->status === 'revoked' || ! $connection->refresh_token) {
                    $this->invalid('Collegamento cTrader da autorizzare.');
                }
                if ($connection->expires_at?->isAfter(now()->addSeconds(60))) {
                    return $connection->access_token;
                }
                $previousToken = $connection->refresh_token;
                $token = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $previousToken]);

                return DB::transaction(function () use ($connection, $previousToken, $token): string {
                    User::whereKey($connection->user_id)->lockForUpdate()->firstOrFail();
                    $locked = CTraderConnection::whereKey($connection->id)->lockForUpdate()->firstOrFail();
                    if ($locked->status === 'revoked' || $locked->refresh_token !== $previousToken) {
                        $this->invalid('Autorizzazione cTrader modificata durante il rinnovo. Ricollega il conto.');
                    }
                    $locked->fill([...$token, 'last_error' => null])->save();
                    foreach (CTraderConnection::where('user_id', $locked->user_id)->whereKeyNot($locked->id)->where('status', '!=', 'revoked')->lockForUpdate()->get() as $other) {
                        if ($other->refresh_token === $previousToken) {
                            $other->fill([...$token, 'last_error' => null])->save();
                        }
                    }

                    return $locked->access_token;
                }, 3);
            });
        } catch (LockTimeoutException) {
            $this->invalid('Rinnovo cTrader già in corso. Riprovare.');
        }
    }

    /** @return array{imported: int, skipped: array<int, array{account_id: string, reason: string}>} */
    public function synchronize(CTraderConnection $connection): array
    {
        abort_unless(app(TradingEnvironment::class)->enabled($connection->environment ?? 'demo'), 422, 'Ambiente cTrader disabilitato.');
        $leases = app(ConnectionLease::class);
        $leaseOwner = (string) Str::uuid();
        if (! $leases->acquire($connection->id, $leaseOwner)) {
            $this->invalid('Collegamento occupato o da autorizzare. Arresta il worker cTrader prima di sincronizzare i conti.');
        }
        $client = null;
        $imported = [];
        $skipped = [];
        try {
            $token = $this->accessToken($connection);
            $client = ($connection->environment ?? 'demo') === 'demo' ? $this->clients->make() : $this->clients->makeEnvironment('live');
            $client->connect();
            $granted = $client->request(2149, ['accessToken' => $token], 2150);
            if (! $this->enumMatches($granted['permissionScope'] ?? null, 'SCOPE_TRADE', 1)) {
                $this->invalid('Autorizzazione cTrader senza permesso di trading.');
            }
            $accounts = $granted['ctidTraderAccount'] ?? [];
            if (! is_array($accounts)) {
                $this->invalid('Risposta cTrader non valida.');
            }
            foreach ($accounts as $account) {
                $leases->renew($connection->id, $leaseOwner);
                $accountId = (string) ($account['ctidTraderAccountId'] ?? '');
                if (! preg_match('/^[1-9][0-9]{0,18}$/D', $accountId) || filter_var($accountId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                    continue;
                }
                if (! array_key_exists('isLive', $account) || $account['isLive'] !== (($connection->environment ?? 'demo') === 'live')) {
                    $skipped[] = ['account_id' => $accountId, 'reason' => 'live_or_unverified_environment'];

                    continue;
                }
                $this->accountResponse($client->request(2102, ['ctidTraderAccountId' => (int) $accountId, 'accessToken' => $token], 2103), $accountId);
                $traderResponse = $this->accountResponse($client->request(2121, ['ctidTraderAccountId' => (int) $accountId], 2122), $accountId);
                $trader = $this->accountResponse($traderResponse['trader'] ?? [], $accountId);
                if (! $this->enumMatches($trader['accessRights'] ?? null, 'FULL_ACCESS', 0)) {
                    $skipped[] = ['account_id' => $accountId, 'reason' => 'trading_access_required'];

                    continue;
                }
                if ((! $this->enumMatches($trader['accountType'] ?? null, 'HEDGED', 0) && ! $this->enumMatches($trader['accountType'] ?? null, 'NETTED', 1)) || ($trader['isLimitedRisk'] ?? false)) {
                    $skipped[] = ['account_id' => $accountId, 'reason' => 'unrestricted_account_required'];

                    continue;
                }
                $assetResponse = $this->accountResponse($client->request(2112, ['ctidTraderAccountId' => (int) $accountId], 2113), $accountId);
                $currencies = $this->assetCurrencies($assetResponse['asset'] ?? []);
                $currency = $currencies[$this->identifier($trader['depositAssetId'] ?? null) ?? ''] ?? null;
                if ($currency === null || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
                    $skipped[] = ['account_id' => $accountId, 'reason' => 'deposit_currency_unavailable'];

                    continue;
                }
                $symbols = $this->symbolData($client, $accountId, $currencies, fn () => $leases->renew($connection->id, $leaseOwner));
                $local = $this->storeAccount($connection, $accountId, $trader, $currency, $symbols, $leaseOwner, $token);
                $imported[] = $local->id;
            }
            DB::transaction(function () use ($connection, $token, $imported, $leaseOwner): void {
                User::whereKey($connection->user_id)->lockForUpdate()->firstOrFail();
                $locked = CTraderConnection::whereKey($connection->id)->lockForUpdate()->firstOrFail();
                if ($locked->status === 'revoked' || $locked->access_token !== $token || $locked->lease_owner !== $leaseOwner || ! $locked->lease_expires_at?->isFuture()) {
                    $this->invalid('Autorizzazione cTrader modificata durante la sincronizzazione.');
                }
                $this->pauseAccounts($locked, $imported);
                $locked->update(['status' => 'connected', 'last_error' => null]);
                AuditEntry::create(['user_id' => $locked->user_id, 'action' => 'ctrader.synced', 'context' => ['account_count' => count($imported)]]);
            }, 3);
        } catch (ProtocolException $exception) {
            CTraderConnection::whereKey($connection->id)->where('lease_owner', $leaseOwner)->where('status', '!=', 'revoked')
                ->update(['status' => 'error', 'last_error' => $this->safeCode($exception->errorCode)]);
            $this->invalid('Sincronizzazione cTrader non riuscita: '.$this->safeCode($exception->errorCode));
        } finally {
            $client?->close();
            $leases->release($connection->id, $leaseOwner);
        }

        return ['imported' => count($imported), 'skipped' => $skipped];
    }

    public function disconnect(CTraderConnection $connection): void
    {
        DB::transaction(function () use ($connection): void {
            User::whereKey($connection->user_id)->lockForUpdate()->firstOrFail();
            $locked = CTraderConnection::whereKey($connection->id)->lockForUpdate()->firstOrFail();
            $locked->update(['status' => 'revoked', 'access_token' => null, 'refresh_token' => null, 'expires_at' => null, 'lease_owner' => null, 'lease_expires_at' => null]);
            $this->pauseAccounts($locked);
            AuditEntry::create(['user_id' => $locked->user_id, 'action' => 'ctrader.disconnected', 'context' => ['connection_id' => $locked->id]]);
        }, 3);
    }

    /** @param list<int> $imported */
    private function pauseAccounts(CTraderConnection $connection, array $imported = []): void
    {
        TradingAccount::where('user_id', $connection->user_id)->where('ctrader_connection_id', $connection->id)
            ->whereNotIn('id', $imported)->where('status', '!=', 'paused')
            ->update([
                'status' => 'paused',
                'config_version' => DB::raw('CASE WHEN config_version < 4294967295 THEN config_version + 1 ELSE 4294967295 END'),
            ]);
    }

    /** @return array{access_token: string, refresh_token: string, expires_at: Carbon} */
    private function tokenRequest(array $parameters): array
    {
        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(10)->get('https://openapi.ctrader.com/apps/token', [
                ...$parameters,
                'client_id' => config('ctrader.client_id'),
                'client_secret' => config('ctrader.client_secret'),
            ]);
        } catch (Throwable) {
            $this->invalid('Servizio di autorizzazione cTrader non raggiungibile.');
        }
        $body = $response->json();
        if (! $response->successful() || ! is_array($body) || ! empty($body['errorCode'])) {
            $this->invalid('Autorizzazione cTrader non riuscita. Ricollega il conto.');
        }
        if (! is_string($body['accessToken'] ?? null) || $body['accessToken'] === '' || ! is_string($body['refreshToken'] ?? null) || $body['refreshToken'] === '' || ! is_numeric($body['expiresIn'] ?? null) || (int) $body['expiresIn'] < 1 || (int) $body['expiresIn'] > 31536000) {
            $this->invalid('Risposta di autorizzazione cTrader non valida.');
        }

        return ['access_token' => $body['accessToken'], 'refresh_token' => $body['refreshToken'], 'expires_at' => now()->addSeconds((int) $body['expiresIn'])];
    }

    /** @return array<int, array<string, mixed>> */
    private function symbolData(DemoClientContract $client, string $accountId, array $currencies, callable $heartbeat): array
    {
        $list = $this->accountResponse($client->request(2114, ['ctidTraderAccountId' => (int) $accountId, 'includeArchivedSymbols' => false], 2115), $accountId)['symbol'] ?? [];
        if (! is_array($list)) {
            $this->invalid('Catalogo simboli cTrader non valido.');
        }
        $light = [];
        foreach ($list as $symbol) {
            $id = is_array($symbol) ? $this->identifier($symbol['symbolId'] ?? null) : null;
            if ($id === null || ! is_string($symbol['symbolName'] ?? null) || ($symbol['enabled'] ?? false) !== true) {
                continue;
            }
            $light[$id] = array_key_exists($id, $light) ? null : $symbol;
        }
        $light = array_filter($light, static fn (?array $symbol): bool => $symbol !== null);
        $result = [];
        foreach (array_chunk(array_keys($light), 50) as $ids) {
            $heartbeat();
            $details = $this->accountResponse($client->request(2116, ['ctidTraderAccountId' => (int) $accountId, 'symbolId' => array_map('intval', $ids)], 2117), $accountId)['symbol'] ?? [];
            if (! is_array($details)) {
                $this->invalid('Specifiche simboli cTrader non valide.');
            }
            $requested = array_fill_keys($ids, true);
            $detailsById = [];
            foreach ($details as $symbol) {
                $id = is_array($symbol) ? $this->identifier($symbol['symbolId'] ?? null) : null;
                if ($id !== null && isset($requested[$id])) {
                    $detailsById[$id] = array_key_exists($id, $detailsById) ? null : $symbol;
                }
            }
            foreach ($detailsById as $id => $symbol) {
                if ($symbol === null) {
                    continue;
                }
                $name = $light[$id]['symbolName'];
                if ($name === '' || mb_strlen($name) > 80 || ! $this->enumMatches($symbol['tradingMode'] ?? null, 'ENABLED', 0)) {
                    continue;
                }
                foreach (['lotSize', 'minVolume', 'maxVolume', 'stepVolume'] as $field) {
                    if (! isset($symbol[$field]) || filter_var($symbol[$field], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                        continue 2;
                    }
                }
                if ((int) $symbol['minVolume'] > (int) $symbol['maxVolume']) {
                    continue;
                }
                $digits = $symbol['digits'] ?? null;
                $digits = (is_int($digits) || is_string($digits)) ? filter_var($digits, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 10]]) : false;
                $result[] = ['broker_symbol_id' => (string) $id, 'name' => $name, 'lot_size' => (int) $symbol['lotSize'],
                    'min_volume' => (int) $symbol['minVolume'], 'max_volume' => (int) $symbol['maxVolume'], 'step_volume' => (int) $symbol['stepVolume'],
                    'digits' => $digits === false ? null : $digits, 'base_currency' => $currencies[$this->identifier($light[$id]['baseAssetId'] ?? null) ?? ''] ?? null,
                    'quote_currency' => $currencies[$this->identifier($light[$id]['quoteAssetId'] ?? null) ?? ''] ?? null, 'enabled' => true, 'details_at' => now()];
            }
        }

        return $result;
    }

    private function storeAccount(CTraderConnection $connection, string $accountId, array $trader, string $currency, array $symbols, string $leaseOwner, string $token): TradingAccount
    {
        return DB::transaction(function () use ($connection, $accountId, $trader, $currency, $symbols, $leaseOwner, $token): TradingAccount {
            User::whereKey($connection->user_id)->lockForUpdate()->firstOrFail();
            $locked = CTraderConnection::whereKey($connection->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'revoked' || $locked->access_token !== $token || $locked->lease_owner !== $leaseOwner || ! $locked->lease_expires_at?->isFuture()) {
                $this->invalid('Collegamento cTrader modificato durante la sincronizzazione. Riprovare.');
            }
            $environment = $locked->environment ?? 'demo';
            abort_unless(app(TradingEnvironment::class)->enabled($environment) && $environment === ($connection->environment ?? 'demo'), 422, 'Ambiente cTrader modificato.');
            $existing = TradingAccount::where('platform', 'ctrader')->where('mode', 'ctrader_'.$environment)->where('broker_account_id', $accountId)->first();
            if ($existing && $existing->user_id !== $connection->user_id) {
                $this->invalid('Un conto cTrader selezionato è già collegato a un altro workspace.');
            }
            $account = $existing ?? new TradingAccount;
            if (! $existing) {
                if (TradingAccount::where('user_id', $connection->user_id)->count() >= 100) {
                    $this->invalid('Limite MVP: 100 conti per utente.');
                }
                if (TradingAccount::where('user_id', $connection->user_id)->where('platform', 'ctrader')->where('broker', 'cTrader '.$environment)->where('login', $accountId)->exists()) {
                    $this->invalid('Identificativo conto già presente. Rinomina il conto paper prima di importare.');
                }
                $account->fill(['user_id' => $connection->user_id, 'name' => 'cTrader '.$environment.' '.($trader['traderLogin'] ?? $accountId), 'platform' => 'ctrader', 'mode' => 'ctrader_'.$environment, 'broker' => 'cTrader '.$environment, 'login' => $accountId]);
            }
            $account->fill(['ctrader_connection_id' => $connection->id, 'broker_account_id' => $accountId,
                'account_type' => $this->enumMatches($trader['accountType'] ?? null, 'NETTED', 1) ? 'NETTED' : 'HEDGED', 'currency' => $currency])->save();
            $existingNames = CTraderSymbol::where('trading_account_id', $account->id)->get(['broker_symbol_id', 'name'])->keyBy('name');
            $importedNames = [];
            foreach ($symbols as $symbol) {
                $existingSymbol = $existingNames->get($symbol['name']);
                if (isset($importedNames[$symbol['name']]) || ($existingSymbol && $existingSymbol->broker_symbol_id !== $symbol['broker_symbol_id'])) {
                    $this->invalid('Catalogo simboli cTrader ambiguo. I nomi non possono essere riassegnati a identificativi diversi.');
                }
                $importedNames[$symbol['name']] = true;
            }
            CTraderSymbol::where('trading_account_id', $account->id)->update(['enabled' => false]);
            foreach (array_chunk($symbols, 250) as $chunk) {
                CTraderSymbol::upsert(array_map(fn (array $symbol): array => ['trading_account_id' => $account->id, ...$symbol], $chunk), ['trading_account_id', 'broker_symbol_id'], ['name', 'lot_size', 'min_volume', 'max_volume', 'step_volume', 'digits', 'base_currency', 'quote_currency', 'enabled', 'details_at']);
            }
            $storedSymbols = CTraderSymbol::where('trading_account_id', $account->id)->get(['broker_symbol_id', 'name'])->keyBy('broker_symbol_id');
            foreach ($symbols as $symbol) {
                if ($storedSymbols->get($symbol['broker_symbol_id'])?->name !== $symbol['name']) {
                    $this->invalid('Catalogo simboli cTrader ambiguo. Sincronizzazione annullata.');
                }
            }

            return $account->refresh();
        }, 3);
    }

    /** @return array<string, ?string> */
    private function assetCurrencies(mixed $assets): array
    {
        if (! is_array($assets)) {
            $this->invalid('Catalogo asset cTrader non valido.');
        }
        $currencies = [];
        foreach ($assets as $asset) {
            $id = is_array($asset) ? $this->identifier($asset['assetId'] ?? null) : null;
            if ($id === null) {
                continue;
            }
            $name = $asset['name'] ?? null;
            $currencies[$id] = array_key_exists($id, $currencies) || ! is_string($name) || ! preg_match('/^[A-Z][A-Z0-9]{0,15}$/D', $name) ? null : $name;
        }

        return $currencies;
    }

    private function identifier(mixed $value): ?string
    {
        return (is_int($value) || is_string($value)) && preg_match('/^[1-9][0-9]{0,18}$/D', (string) $value)
            && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false ? (string) $value : null;
    }

    private function accountResponse(mixed $response, string $accountId): array
    {
        if (! is_array($response)) {
            $this->invalid('Risposta cTrader non valida.');
        }
        if (array_key_exists('ctidTraderAccountId', $response) && $this->identifier($response['ctidTraderAccountId']) !== $accountId) {
            $this->invalid('Identità del conto nella risposta cTrader non corrispondente.');
        }

        return $response;
    }

    private function enumMatches(mixed $value, string $name, int $number): bool
    {
        return $value === $name || $value === $number || $value === (string) $number;
    }

    private function requireConfiguration(): void
    {
        if (! $this->configured()) {
            $this->invalid('Configura CTRADER_CLIENT_ID, CTRADER_CLIENT_SECRET e CTRADER_REDIRECT_URI sul server.');
        }
    }

    private function safeCode(string $code): string
    {
        return preg_match('/^[A-Z0-9_]{1,80}$/D', $code) ? $code : 'CTRADER_ERROR';
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['ctrader' => $message]);
    }
}
