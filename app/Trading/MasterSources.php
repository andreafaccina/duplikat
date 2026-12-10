<?php

namespace App\Trading;

use App\Models\CTraderConnection;
use App\Models\CTraderSymbol;
use App\Models\TerminalLink;
use App\Models\TradingAccount;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

class MasterSources
{
    /** Caller holds the owner lock and the cTrader lease. Missing snapshots never mean an empty account. */
    public function publish(TradingAccount $account, array $positions): void
    {
        DB::table('broker_position_snapshots')->updateOrInsert(['trading_account_id' => $account->id], [
            'ctrader_connection_id' => $account->ctrader_connection_id,
            'positions' => json_encode(array_values($positions), JSON_THROW_ON_ERROR), 'observed_at' => now(),
        ]);
    }

    /** @return array{account: TradingAccount, positions: array, symbols: array, account_state: array, observed_at: CarbonImmutable}|null */
    public function terminal(TradingAccount $account): ?array
    {
        $environment = app(TradingEnvironment::class)->forAccount($account);
        if ($environment === null) {
            return null;
        }
        if (in_array($account->mode, ['terminal_demo', 'terminal_live'], true)) {
            $link = TerminalLink::where('user_id', $account->user_id)->where('trading_account_id', $account->id)->with('snapshot')->first();
            if (! $link || $link->status !== 'online' || ! $link->last_seen_at?->gt(now()->subSeconds(15))
                || ! $link->snapshot?->continuity_ok || ! $link->snapshot->observed_at->gt(now()->subSeconds(15))
                || ! ($link->snapshot->account_state['connected'] ?? false)
                || ($link->snapshot->account_state['demo'] ?? true) !== ($environment === 'demo')) {
                return null;
            }

            return ['account' => $account, 'positions' => $link->snapshot->source_positions ?? $link->snapshot->positions, 'symbols' => $link->snapshot->symbols,
                'account_state' => $link->snapshot->account_state, 'observed_at' => $link->snapshot->observed_at];
        }
        if (! in_array($account->mode, ['ctrader_demo', 'ctrader_live'], true)) {
            return null;
        }
        $snapshot = $this->cTraderSnapshot($account);
        if ($snapshot === null) {
            return null;
        }
        $symbols = CTraderSymbol::where('trading_account_id', $account->id)->get()->keyBy('broker_symbol_id');
        $positions = [];
        try {
            foreach ($snapshot['positions'] as $position) {
                $spec = $symbols->get((string) ($position['tradeData']['symbolId'] ?? ''));
                if (! $spec || ! $spec->enabled || $spec->lot_size < 1 || ! in_array($position['tradeData']['tradeSide'] ?? null, [1, 2, 'BUY', 'SELL'], true)) {
                    return null;
                }
                [$volume, $remainder] = BigInteger::of($position['tradeData']['volume'])->multipliedBy(1000000)->quotientAndRemainder($spec->lot_size);
                if (! $remainder->isZero() || ! $volume->isPositive()) {
                    return null;
                }
                $positions[] = ['position_ref' => (string) $position['positionId'], 'ticket' => (string) $position['positionId'],
                    'symbol' => $spec->name, 'side' => in_array($position['tradeData']['tradeSide'], [1, 'BUY'], true) ? 'buy' : 'sell',
                    'volume_micros' => $volume->toInt(), 'opened_at' => (int) $position['tradeData']['openTimestamp'],
                    'stop_loss' => (string) ($position['stopLoss'] ?? '0'), 'take_profit' => (string) ($position['takeProfit'] ?? '0'),
                    'magic' => 0, 'comment' => ''];
            }
        } catch (Throwable) {
            return null;
        }

        return ['account' => $account, 'positions' => $positions, 'symbols' => $symbols->filter(fn ($symbol) => $symbol->enabled
            && $symbol->details_at?->gte(now()->subSeconds((int) config('ctrader.symbol_max_age_seconds', 86400))) && $symbol->details_at->lte(now()))
            ->map(fn ($symbol) => $this->terminalSpec($symbol))->values()->all(),
            'account_state' => ['connected' => true, 'trade_allowed' => true, 'hedged' => $account->account_type === 'HEDGED'], 'observed_at' => $snapshot['observed_at']];
    }

    /** @return array{positions: array, observed_at: CarbonImmutable}|null */
    public function cTraderSnapshot(TradingAccount $account): ?array
    {
        $environment = app(TradingEnvironment::class)->forAccount($account);
        $connection = CTraderConnection::where('user_id', $account->user_id)->find($account->ctrader_connection_id, ['id', 'status', 'lease_expires_at', 'environment']);
        if ($environment === null || ! $connection || ($connection->environment ?? 'demo') !== $environment
            || ! in_array($connection->status, ['connected', 'connecting'], true) || ! $connection->lease_expires_at?->isFuture()) {
            return null;
        }
        $row = DB::table('broker_position_snapshots')->where('trading_account_id', $account->id)->where('ctrader_connection_id', $connection->id)->first();
        if (! $row || ! CarbonImmutable::parse($row->observed_at)->gt(now()->subSeconds(15))) {
            return null;
        }

        return ['positions' => json_decode($row->positions, true, flags: JSON_THROW_ON_ERROR), 'observed_at' => CarbonImmutable::parse($row->observed_at)];
    }

    public function terminalSpec(CTraderSymbol $symbol): array
    {
        return ['name' => $symbol->name, 'contract_size' => (string) BigDecimal::ofUnscaledValue($symbol->lot_size, 2),
            'min_lot_micros' => $symbol->lot_size > 0 ? BigInteger::of($symbol->min_volume)->multipliedBy(1000000)->quotient($symbol->lot_size)->toInt() : 0,
            'max_lot_micros' => $symbol->lot_size > 0 ? BigInteger::of($symbol->max_volume)->multipliedBy(1000000)->quotient($symbol->lot_size)->toInt() : 0,
            'lot_step_micros' => $symbol->lot_size > 0 ? BigInteger::of($symbol->step_volume)->multipliedBy(1000000)->quotient($symbol->lot_size)->toInt() : 0,
            'digits' => $symbol->digits, 'base_currency' => $symbol->base_currency, 'quote_currency' => $symbol->quote_currency,
            'isin' => $symbol->isin, 'expiration_at' => $symbol->expiration_at];
    }

    public function cTraderSymbol(TradingAccount $account, string $symbolId): ?CTraderSymbol
    {
        if (app(TradingEnvironment::class)->accountAllowed($account) && in_array($account->mode, ['ctrader_demo', 'ctrader_live'], true)) {
            return CTraderSymbol::where('trading_account_id', $account->id)->where('broker_symbol_id', $symbolId)->first();
        }
        $snapshot = $this->terminal($account);
        $spec = collect($snapshot['symbols'] ?? [])->firstWhere('name', $symbolId);
        if (! $spec) {
            return null;
        }

        return $this->terminalSymbol($account, $spec, $snapshot['observed_at']);
    }

    private function terminalSymbol(TradingAccount $account, array $spec, CarbonImmutable $observedAt): ?CTraderSymbol
    {
        try {
            $lotSize = BigDecimal::of($spec['contract_size'])->multipliedBy(100)->toBigInteger()->toInt();
            if ($lotSize < 1) {
                return null;
            }

            return new CTraderSymbol(['trading_account_id' => $account->id, 'broker_symbol_id' => $spec['name'], 'name' => $spec['name'],
                'lot_size' => $lotSize, 'min_volume' => 1, 'max_volume' => PHP_INT_MAX, 'step_volume' => 1,
                'digits' => $spec['digits'], 'base_currency' => $spec['base_currency'] ?? null, 'quote_currency' => $spec['quote_currency'] ?? null,
                'isin' => $spec['isin'] ?? null, 'expiration_at' => $spec['expiration_at'] ?? null,
                'enabled' => true, 'details_at' => $observedAt]);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array|null Raw cTrader-shaped source positions from a fresh terminal snapshot. */
    public function cTraderPositions(TradingAccount $account): ?array
    {
        $snapshot = $this->terminal($account);
        if ($snapshot === null) {
            return null;
        }
        $positions = [];
        $catalog = collect($snapshot['symbols'])->keyBy('name');
        try {
            foreach ($snapshot['positions'] as $source) {
                $spec = $catalog->get($source['symbol']);
                $symbol = $spec ? $this->terminalSymbol($account, $spec, $snapshot['observed_at']) : null;
                if (! $symbol) {
                    return null;
                }
                [$volume, $remainder] = BigInteger::of($source['volume_micros'])->multipliedBy($symbol->lot_size)->quotientAndRemainder(1000000);
                if (! $remainder->isZero() || ! $volume->isPositive()) {
                    return null;
                }
                $positions[$source['position_ref']] = ['positionId' => $source['position_ref'], 'positionStatus' => 1,
                    'tradeData' => ['symbolId' => $symbol->broker_symbol_id, 'volume' => $volume->toInt(), 'tradeSide' => $source['side'] === 'buy' ? 1 : 2,
                        'openTimestamp' => $source['opened_at']], 'stopLoss' => $source['stop_loss'], 'takeProfit' => $source['take_profit']];
            }
        } catch (Throwable) {
            return null;
        }

        return $positions;
    }
}
