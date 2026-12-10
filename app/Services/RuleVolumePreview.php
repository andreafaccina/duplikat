<?php

namespace App\Services;

use App\Models\CopyRule;
use App\Models\CTraderConnection;
use App\Models\CTraderSymbol;
use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Models\TradingAccount;
use App\Trading\CTrader\CTraderSymbolMapping;
use App\Trading\Terminal\TerminalSymbolMapping;
use App\Trading\TradingEnvironment;
use App\Trading\VolumeSizer;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

class RuleVolumePreview
{
    public function __construct(private VolumeSizer $sizer, private TerminalSymbolMapping $mapping, private CTraderSymbolMapping $ctraderMapping) {}

    /** @param array<string, mixed> $data Validated draft settings; no operational rule is saved. */
    public function forUser(int $userId, array $data): array
    {
        $accounts = TradingAccount::where('user_id', $userId)->whereIn('id', [$data['master_account_id'], $data['follower_account_id']])
            ->get(['id', 'mode', 'platform', 'ctrader_connection_id', 'account_type', 'min_lot_micros', 'lot_step_micros', 'max_order_micros'])->keyBy('id');
        $master = $accounts->get($data['master_account_id']);
        $follower = $accounts->get($data['follower_account_id']);
        abort_if($master === null || $follower === null, 404);
        $rule = new CopyRule(['symbols' => [$data['symbol']], 'symbol_mappings' => $data['symbol_mappings'] ?? null]);
        $pair = $this->mapping->pair($rule, $data['symbol']);
        $now = CarbonImmutable::now('UTC');
        $environments = app(TradingEnvironment::class);
        $environment = $environments->forAccount($master);
        $brokerPair = $environment !== null && $environments->accountAllowed($follower, $environment);
        $source = match (true) {
            $master->mode === 'paper' && $follower->mode === 'paper' => 'paper',
            $brokerPair && str_starts_with($master->mode, 'terminal_') && str_starts_with($follower->mode, 'terminal_') => 'terminals',
            $brokerPair && str_starts_with($master->mode, 'ctrader_') && str_starts_with($follower->mode, 'ctrader_') => 'ctrader',
            $brokerPair => str_starts_with($follower->mode, 'ctrader_') ? 'ctrader' : 'terminals',
            default => null,
        };
        $result = ['generated_at' => $now->toIso8601String(), 'source' => $source, 'state' => 'unavailable', 'detail_code' => 'unsupported_pair',
            'symbol' => ['canonical' => $data['symbol'], 'master' => $pair['master'], 'follower' => $pair['follower']],
            'specifications_as_of' => null, 'volume' => null];
        $orderLimit = $this->positiveInteger($follower->getAttributes()['max_order_micros'] ?? null);
        if ($source === null) {
            return $result;
        }
        if ($orderLimit === null) {
            return $this->unavailable($result, 'invalid_symbol_specifications');
        }
        try {
            if ($master->mode !== $follower->mode) {
                return $this->cross($result, $userId, $master, $follower, $pair, $data, $orderLimit, $now);
            }

            return match ($source) {
                'paper' => $this->paper($result, $follower, $data, $orderLimit),
                'terminals' => $this->terminals($result, $userId, $master, $follower, $pair, $data, $orderLimit, $now),
                'ctrader' => $this->ctrader($result, $userId, $master, $follower, $pair, $data, $orderLimit, $now),
            };
        } catch (MathException|InvalidArgumentException|\ArithmeticError) {
            return $this->unavailable($result, 'sizing_unavailable');
        }
    }

    private function paper(array $result, TradingAccount $follower, array $data, int $orderLimit): array
    {
        if ($result['symbol']['master'] !== $data['symbol'] || $result['symbol']['follower'] !== $data['symbol']) {
            return $this->unavailable($result, 'mapping_mismatch');
        }
        $minimum = $this->positiveInteger($follower->getAttributes()['min_lot_micros'] ?? null);
        $step = $this->positiveInteger($follower->getAttributes()['lot_step_micros'] ?? null);
        if ($minimum === null || $step === null) {
            return $this->unavailable($result, 'invalid_symbol_specifications');
        }
        $sized = $this->sizer->microLots($data['master_volume_micros'], $data['multiplier_bps'], $data['fixed_volume_micros'], $step);

        return $this->calculated($result, $sized, $data['master_volume_micros'], $minimum, $step, null, 1000000, $orderLimit, 'micro_lots');
    }

    private function terminals(array $result, int $userId, TradingAccount $master, TradingAccount $follower, array $pair, array $data, int $orderLimit, CarbonImmutable $now): array
    {
        $links = TerminalLink::where('user_id', $userId)->whereIn('trading_account_id', [$master->id, $follower->id])->where('status', '!=', 'revoked')
            ->get(['id', 'trading_account_id'])->keyBy('trading_account_id');
        if (! $links->has($master->id) || ! $links->has($follower->id)) {
            return $this->unavailable($result, 'connection_unavailable');
        }
        $snapshots = TerminalSnapshot::whereIn('terminal_link_id', $links->pluck('id'))->get(['id', 'terminal_link_id', 'symbols', 'observed_at'])->keyBy('terminal_link_id');
        $source = $snapshots->get($links->get($master->id)->id);
        $target = $snapshots->get($links->get($follower->id)->id);
        if (! $source?->observed_at || ! $target?->observed_at) {
            return $this->unavailable($result, 'specifications_unavailable');
        }
        $result['specifications_as_of'] = min($source->observed_at, $target->observed_at)->utc()->toIso8601String();
        foreach ([$source->observed_at, $target->observed_at] as $at) {
            if ($at->isAfter($now) || $at->isBefore($now->subSeconds(30))) {
                return $this->unavailable($result, 'specifications_stale');
            }
        }
        $sourceSpec = $this->terminalSpec($source->symbols, $pair['master']);
        $targetSpec = $this->terminalSpec($target->symbols, $pair['follower']);
        if ($sourceSpec === null || $targetSpec === null) {
            return $this->unavailable($result, 'specifications_unavailable');
        }
        if (! $this->mapping->compatible($sourceSpec, $targetSpec, $data['symbol'], $pair['master'], $pair['follower'])) {
            return $this->unavailable($result, 'mapping_mismatch');
        }
        $minimum = $this->positiveInteger($targetSpec['min_lot_micros'] ?? null);
        $step = $this->positiveInteger($targetSpec['lot_step_micros'] ?? null);
        $maximum = $this->positiveInteger($targetSpec['max_lot_micros'] ?? null);
        if ($minimum === null || $step === null || $maximum === null || $maximum < $minimum) {
            return $this->unavailable($result, 'invalid_symbol_specifications');
        }
        $sized = $this->sizer->microLots($data['master_volume_micros'], $data['multiplier_bps'], $data['fixed_volume_micros'], $step);

        return $this->calculated($result, $sized, $data['master_volume_micros'], $minimum, $step, $maximum, 1000000, $orderLimit, 'micro_lots');
    }

    private function ctrader(array $result, int $userId, TradingAccount $master, TradingAccount $follower, array $pair, array $data, int $orderLimit, CarbonImmutable $now): array
    {
        if (! $master->ctrader_connection_id || $master->ctrader_connection_id !== $follower->ctrader_connection_id || ! in_array($master->account_type, ['HEDGED', 'NETTED'], true) || $follower->account_type !== 'HEDGED') {
            return $this->unavailable($result, 'unsupported_pair');
        }
        if (! CTraderConnection::where('user_id', $userId)->whereKey($master->ctrader_connection_id)->where('environment', app(TradingEnvironment::class)->forAccount($master))->where('status', '!=', 'revoked')->select('id')->exists()) {
            return $this->unavailable($result, 'connection_unavailable');
        }
        $catalog = CTraderSymbol::whereIn('trading_account_id', [$master->id, $follower->id])->whereIn('name', array_values($pair))
            ->get(['id', 'trading_account_id', 'broker_symbol_id', 'name', 'lot_size', 'min_volume', 'max_volume', 'step_volume', 'enabled', 'details_at', 'digits', 'base_currency', 'quote_currency']);
        $sources = $catalog->filter(fn (CTraderSymbol $symbol): bool => $symbol->trading_account_id === $master->id && $symbol->name === $pair['master'])->values();
        $targets = $catalog->filter(fn (CTraderSymbol $symbol): bool => $symbol->trading_account_id === $follower->id && $symbol->name === $pair['follower'])->values();
        if ($sources->count() !== 1 || $targets->count() !== 1 || ! $sources[0]->enabled || ! $targets[0]->enabled) {
            return $this->unavailable($result, 'specifications_unavailable');
        }
        $source = $sources[0];
        $target = $targets[0];
        if (! $source->details_at || ! $target->details_at) {
            return $this->unavailable($result, 'specifications_unavailable');
        }
        $result['specifications_as_of'] = min($source->details_at, $target->details_at)->utc()->toIso8601String();
        foreach ([$source->details_at, $target->details_at] as $at) {
            if ($at->isAfter($now) || $at->isBefore($now->subSeconds((int) config('ctrader.symbol_max_age_seconds', 86400)))) {
                return $this->unavailable($result, 'specifications_stale');
            }
        }
        $sourceLot = $this->positiveInteger($source->getAttributes()['lot_size'] ?? null);
        $targetLot = $this->positiveInteger($target->getAttributes()['lot_size'] ?? null);
        $minimum = $this->positiveInteger($target->getAttributes()['min_volume'] ?? null);
        $step = $this->positiveInteger($target->getAttributes()['step_volume'] ?? null);
        $maximum = $this->positiveInteger($target->getAttributes()['max_volume'] ?? null);
        if ($sourceLot === null || $targetLot === null || $minimum === null || $step === null || $maximum === null || $maximum < $minimum) {
            return $this->unavailable($result, 'invalid_symbol_specifications');
        }
        if (! $this->ctraderMapping->compatible($source, $target, $data['symbol'])) {
            return $this->unavailable($result, 'mapping_mismatch');
        }
        [$nativeSource, $remainder] = BigInteger::of($data['master_volume_micros'])->multipliedBy($sourceLot)->quotientAndRemainder(1000000);
        if (! $remainder->isZero() || ! $nativeSource->isPositive() || $nativeSource->isGreaterThan(PHP_INT_MAX)) {
            return $this->unavailable($result, 'master_volume_not_representable');
        }
        $sized = $this->sizer->cTrader($nativeSource->toInt(), $data['multiplier_bps'], $data['fixed_volume_micros'], $sourceLot, $targetLot, $step);

        return $this->calculated($result, $sized, $nativeSource->toInt(), $minimum, $step, $maximum, $targetLot, $orderLimit, 'ctrader_cents');
    }

    private function cross(array $result, int $userId, TradingAccount $master, TradingAccount $follower, array $pair, array $data, int $orderLimit, CarbonImmutable $now): array
    {
        $specs = [];
        $dates = [];
        foreach (['master' => $master, 'follower' => $follower] as $side => $account) {
            if (in_array($account->mode, ['terminal_demo', 'terminal_live'], true)) {
                $link = TerminalLink::where('user_id', $userId)->where('trading_account_id', $account->id)->where('status', '!=', 'revoked')->first(['id']);
                if ($link === null) {
                    return $this->unavailable($result, 'connection_unavailable');
                }
                $snapshot = TerminalSnapshot::where('terminal_link_id', $link->id)->first(['symbols', 'observed_at']);
                if ($snapshot?->observed_at === null) {
                    return $this->unavailable($result, 'specifications_unavailable');
                }
                if ($snapshot->observed_at->isAfter($now) || $snapshot->observed_at->isBefore($now->subSeconds(30))) {
                    return $this->unavailable($result, 'specifications_stale');
                }
                $spec = $this->terminalSpec($snapshot->symbols, $pair[$side]);
                if ($spec === null) {
                    return $this->unavailable($result, 'specifications_unavailable');
                }
                $specs[$side] = $spec;
                $dates[] = $snapshot->observed_at;
            } else {
                if (! in_array($account->account_type, $side === 'master' ? ['HEDGED', 'NETTED'] : ['HEDGED'], true) || ! $account->ctrader_connection_id) {
                    return $this->unavailable($result, 'unsupported_pair');
                }
                if (! CTraderConnection::where('user_id', $userId)->whereKey($account->ctrader_connection_id)->where('environment', app(TradingEnvironment::class)->forAccount($account))->where('status', '!=', 'revoked')->exists()) {
                    return $this->unavailable($result, 'connection_unavailable');
                }
                $candidates = CTraderSymbol::where('trading_account_id', $account->id)->where('name', $pair[$side])
                    ->get(['name', 'lot_size', 'min_volume', 'max_volume', 'step_volume', 'enabled', 'details_at', 'digits', 'base_currency', 'quote_currency'])
                    ->filter(fn (CTraderSymbol $symbol): bool => $symbol->name === $pair[$side])->values();
                if ($candidates->count() !== 1 || ! $candidates[0]->enabled || $candidates[0]->details_at === null) {
                    return $this->unavailable($result, 'specifications_unavailable');
                }
                $symbol = $candidates[0];
                if ($symbol->details_at->isAfter($now) || $symbol->details_at->isBefore($now->subSeconds((int) config('ctrader.symbol_max_age_seconds', 86400)))) {
                    return $this->unavailable($result, 'specifications_stale');
                }
                $lotSize = $this->positiveInteger($symbol->getAttributes()['lot_size'] ?? null);
                if ($lotSize === null) {
                    return $this->unavailable($result, 'invalid_symbol_specifications');
                }
                $specs[$side] = ['name' => $symbol->name, 'contract_size' => (string) BigDecimal::ofUnscaledValue($lotSize, 2),
                    'base_currency' => $symbol->base_currency, 'quote_currency' => $symbol->quote_currency, 'digits' => $symbol->digits,
                    'native_lot_size' => $lotSize, 'min_volume' => $symbol->getAttributes()['min_volume'],
                    'max_volume' => $symbol->getAttributes()['max_volume'], 'step_volume' => $symbol->getAttributes()['step_volume']];
                $dates[] = $symbol->details_at;
            }
        }
        $result['specifications_as_of'] = min($dates)->utc()->toIso8601String();
        if (! $this->mapping->compatible($specs['master'], $specs['follower'], $data['symbol'], $pair['master'], $pair['follower'])) {
            return $this->unavailable($result, 'mapping_mismatch');
        }
        if (str_starts_with($master->mode, 'ctrader_') || str_starts_with($follower->mode, 'ctrader_')) {
            $sourceLot = BigDecimal::of($specs['master']['contract_size'])->multipliedBy(100)->toBigInteger();
            if (! $sourceLot->isPositive() || $sourceLot->isGreaterThan(PHP_INT_MAX)) {
                return $this->unavailable($result, 'master_volume_not_representable');
            }
            [$nativeSource, $remainder] = BigInteger::of($data['master_volume_micros'])->multipliedBy($sourceLot)->quotientAndRemainder(1000000);
            if (! $remainder->isZero() || ! $nativeSource->isPositive() || $nativeSource->isGreaterThan(PHP_INT_MAX)) {
                return $this->unavailable($result, 'master_volume_not_representable');
            }
        }
        $target = $specs['follower'];
        $ctrader = str_starts_with($follower->mode, 'ctrader_');
        $minimum = $this->positiveInteger($target[$ctrader ? 'min_volume' : 'min_lot_micros'] ?? null);
        $step = $this->positiveInteger($target[$ctrader ? 'step_volume' : 'lot_step_micros'] ?? null);
        $maximum = $this->positiveInteger($target[$ctrader ? 'max_volume' : 'max_lot_micros'] ?? null);
        if ($minimum === null || $step === null || $maximum === null || $maximum < $minimum) {
            return $this->unavailable($result, 'invalid_symbol_specifications');
        }
        if ($ctrader) {
            $sized = $this->sizer->cTrader($nativeSource->toInt(), $data['multiplier_bps'], $data['fixed_volume_micros'], $sourceLot->toInt(), $target['native_lot_size'], $step);

            return $this->calculated($result, $sized, $nativeSource->toInt(), $minimum, $step, $maximum, $target['native_lot_size'], $orderLimit, 'ctrader_cents');
        }
        $sized = $this->sizer->microLots($data['master_volume_micros'], $data['multiplier_bps'], $data['fixed_volume_micros'], $step);

        return $this->calculated($result, $sized, $data['master_volume_micros'], $minimum, $step, $maximum, 1000000, $orderLimit, 'micro_lots');
    }

    /** @param array{requested: BigInteger, rounded: BigInteger} $sized */
    private function calculated(array $result, array $sized, int $source, int $minimum, int $step, ?int $maximum, int $unitsPerLot, int $orderLimit, string $unit): array
    {
        $truncated = false;
        $orderMicros = $sized['rounded']->multipliedBy(1000000)->quotient($unitsPerLot);
        $detail = match (true) {
            $sized['rounded']->isLessThan($minimum) => 'below_minimum_volume',
            $maximum !== null && $sized['rounded']->isGreaterThan($maximum) => 'above_maximum_volume',
            $orderMicros->isGreaterThan($orderLimit) => 'max_order_exceeded',
            default => null,
        };
        $volume = ['unit' => 'lots', 'requested' => $this->lots($sized['requested'], $unitsPerLot, $truncated),
            'rounded' => $this->lots($sized['rounded'], $unitsPerLot, $truncated), 'minimum' => $this->lots(BigInteger::of($minimum), $unitsPerLot, $truncated),
            'step' => $this->lots(BigInteger::of($step), $unitsPerLot, $truncated),
            'maximum' => $maximum === null ? null : $this->lots(BigInteger::of($maximum), $unitsPerLot, $truncated),
            'account_order_limit' => $this->lots(BigInteger::of($orderLimit), 1000000, $truncated), 'lots_truncated' => $truncated,
            'native' => ['unit' => $unit, 'source' => (string) $source, 'requested' => (string) $sized['requested'], 'rounded' => (string) $sized['rounded'],
                'minimum' => (string) $minimum, 'step' => (string) $step, 'maximum' => $maximum === null ? null : (string) $maximum]];

        return [...$result, 'state' => 'calculated', 'detail_code' => $detail, 'volume' => $volume];
    }

    private function lots(BigInteger $native, int $unitsPerLot, bool &$truncated): string
    {
        [$micros, $remainder] = $native->multipliedBy(1000000)->quotientAndRemainder($unitsPerLot);
        $truncated = $truncated || ! $remainder->isZero();
        [$whole, $fraction] = $micros->quotientAndRemainder(1000000);

        return $whole.'.'.str_pad((string) $fraction, 6, '0', STR_PAD_LEFT);
    }

    private function terminalSpec(mixed $symbols, string $name): ?array
    {
        if (! is_array($symbols)) {
            return null;
        }
        $matches = array_values(array_filter($symbols, fn (mixed $spec): bool => is_array($spec) && ($spec['name'] ?? null) === $name));

        return count($matches) === 1 ? $matches[0] : null;
    }

    private function positiveInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (! is_string($value) || preg_match('/^[1-9][0-9]{0,18}$/D', $value) !== 1) {
            return null;
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $integer === false ? null : $integer;
    }

    private function unavailable(array $result, string $detail): array
    {
        return [...$result, 'state' => 'unavailable', 'detail_code' => $detail, 'volume' => null];
    }
}
