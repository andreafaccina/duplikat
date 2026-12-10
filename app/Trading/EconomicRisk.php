<?php

namespace App\Trading;

use App\Models\CopyRule;
use App\Models\TradingAccount;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

class EconomicRisk
{
    public function __construct(private RiskSettings $settings, private EconomicSnapshot $snapshots,
        private RiskVolumeSizer $sizer, private VolumeSizer $volumes) {}

    /**
     * Exact opening sizing in the caller's native volume unit; broker min/max and every other opening gate remain in the caller.
     * The SL estimate excludes commission, swap, slippage and gaps. No reduction/close path uses this service.
     *
     * @param  array<string, mixed>|null  $instrument  Broker quote/tick-value snapshot in follower deposit currency.
     * @return array{requested: BigInteger|null, rounded: BigInteger|null, reason: string|null, estimated_loss: string|null}
     */
    public function opening(CopyRule $rule, TradingAccount $master, TradingAccount $follower, int $masterUnits,
        int $sourceUnitsPerLot, int $targetUnitsPerLot, int $stepUnits, ?array $instrument = null,
        ?string $side = null, ?string $stopLoss = null): array
    {
        $policy = $rule->risk_policy;
        $limits = $follower->risk_limits;
        $environments = app(TradingEnvironment::class);
        if (($master->mode !== 'paper' || $follower->mode !== 'paper')
            && (($environment = $environments->forAccount($master)) === null || ! $environments->accountAllowed($follower, $environment))) {
            return $this->rejected('risk_configuration_invalid');
        }
        if (($rule->getAttributes()['risk_policy'] ?? null) !== null && $policy === null
            || ($follower->getAttributes()['risk_limits'] ?? null) !== null && $limits === null
            || ! $this->settings->validPolicy($policy) || ! $this->settings->validLimits($limits)
            || ($policy !== null && $rule->fixed_volume_micros !== null)
            || ! $rule->hasValidVolumeSizing() || $masterUnits <= 0 || $sourceUnitsPerLot <= 0 || $targetUnitsPerLot <= 0 || $stepUnits <= 0) {
            return $this->rejected('risk_configuration_invalid');
        }
        $target = $follower->economic_snapshot;
        if (($policy !== null || $limits !== null) && ! $this->snapshots->valid($follower, $target)) {
            return $this->rejected('risk_snapshot_unavailable');
        }
        if ($limits !== null) {
            if ($limits['currency'] !== $follower->currency) {
                return $this->rejected('risk_currency_mismatch');
            }
            if (($reason = $this->thresholdRejection($limits, $target)) !== null) {
                return $this->rejected($reason);
            }
        }

        $lossPerLot = null;
        if (($policy['mode'] ?? null) === 'risk_percent' || isset($limits['max_trade_risk'])) {
            $lossPerLot = $this->lossPerLot($instrument, $follower, $side, $stopLoss);
            if (is_string($lossPerLot)) {
                return $this->rejected($lossPerLot);
            }
        }
        if (($policy['mode'] ?? null) === 'equity_proportional') {
            $source = $master->economic_snapshot;
            if (! $this->snapshots->valid($master, $source)) {
                return $this->rejected('risk_master_snapshot_unavailable');
            }
            if ($source['currency'] !== $target['currency']) {
                return $this->rejected('risk_currency_conversion_unavailable');
            }
            if (! BigDecimal::of($source['equity'])->isPositive() || ! BigDecimal::of($target['equity'])->isPositive()) {
                return $this->rejected('risk_equity_non_positive');
            }
            $sized = $this->sizer->equity($masterUnits, (int) $rule->multiplier_bps, $sourceUnitsPerLot, $targetUnitsPerLot,
                $stepUnits, $source['equity'], $target['equity']);
        } elseif (($policy['mode'] ?? null) === 'risk_percent') {
            if (! BigDecimal::of($target['equity'])->isPositive()) {
                return $this->rejected('risk_equity_non_positive');
            }
            $sized = $this->sizer->percent($target['equity'], $policy['risk_bps'], (string) $lossPerLot, $targetUnitsPerLot, $stepUnits);
        } else {
            $sized = $this->volumes->cTrader($masterUnits, (int) $rule->multiplier_bps, $rule->fixed_volume_micros,
                $sourceUnitsPerLot, $targetUnitsPerLot, $stepUnits);
        }

        $estimated = $lossPerLot?->multipliedBy($sized['rounded'])->dividedBy($targetUnitsPerLot);
        if (isset($limits['max_trade_risk']) && $estimated->isGreaterThan(BigDecimal::of($limits['max_trade_risk']))) {
            return $this->rejected('max_trade_risk_exceeded');
        }

        return [...$sized, 'reason' => null, 'estimated_loss' => $estimated === null ? null : (string) $estimated->toScale(8, RoundingMode::Ceiling)];
    }

    /** @param array<string, mixed> $limits @param array<string, mixed> $snapshot */
    private function thresholdRejection(array $limits, array $snapshot): ?string
    {
        if (isset($limits['min_free_margin'])) {
            if ($snapshot['free_margin'] === null) {
                return 'risk_margin_unavailable';
            }
            if (BigDecimal::of($snapshot['free_margin'])->isLessThan($limits['min_free_margin'])) {
                return 'min_free_margin_breached';
            }
        }
        if (isset($limits['min_margin_level_bps'])) {
            if ($snapshot['margin_used'] === null) {
                return 'risk_margin_unavailable';
            }
            if (BigDecimal::of($snapshot['margin_used'])->isPositive()
                && BigDecimal::of($snapshot['equity'])->multipliedBy(10000)
                    ->isLessThan(BigDecimal::of($snapshot['margin_used'])->multipliedBy($limits['min_margin_level_bps']))) {
                return 'min_margin_level_breached';
            }
        }
        if (isset($limits['max_floating_loss'])
            && BigDecimal::of($snapshot['unrealized_pnl'])->isLessThan(BigDecimal::of($limits['max_floating_loss'])->negated())) {
            return 'max_floating_loss_exceeded';
        }

        return null;
    }

    /** @param array<string, mixed>|null $instrument */
    private function lossPerLot(?array $instrument, TradingAccount $follower, ?string $side, ?string $stopLoss): BigRational|string
    {
        if ($instrument === null || ($instrument['source'] ?? null) !== 'terminal_broker'
            || ! in_array($follower->platform, ['mt4', 'mt5'], true) || ! in_array($follower->mode, ['terminal_demo', 'terminal_live'], true)
            || ! app(TradingEnvironment::class)->accountAllowed($follower)
            || ! $this->snapshots->fresh($instrument['observed_at'] ?? null)
            || ($instrument['currency'] ?? null) !== $follower->currency || ($instrument['linear'] ?? null) !== true) {
            return 'risk_symbol_economics_unavailable';
        }
        foreach (['tick_size', 'tick_value_loss', 'bid', 'ask'] as $field) {
            if (! is_string($instrument[$field] ?? null) || preg_match('/^[0-9]{1,14}(\.[0-9]{1,10})?$/D', $instrument[$field]) !== 1
                || ! BigDecimal::of($instrument[$field])->isPositive()) {
                return 'risk_symbol_economics_unavailable';
            }
        }
        if (BigDecimal::of($instrument['ask'])->isLessThan($instrument['bid'])) {
            return 'risk_symbol_economics_unavailable';
        }
        if (! in_array($side, ['buy', 'sell'], true) || ! is_string($stopLoss)
            || preg_match('/^[0-9]{1,14}(\.[0-9]{1,10})?$/D', $stopLoss) !== 1 || ! BigDecimal::of($stopLoss)->isPositive()) {
            return 'risk_stop_loss_required';
        }
        $stop = BigDecimal::of($stopLoss);
        $entry = BigDecimal::of($instrument[$side === 'buy' ? 'ask' : 'bid']);
        if (($side === 'buy' && ! $stop->isLessThan($instrument['bid']))
            || ($side === 'sell' && ! $stop->isGreaterThan($instrument['ask']))) {
            return 'risk_stop_loss_invalid';
        }
        $distance = $side === 'buy' ? $entry->minus($stop) : $stop->minus($entry);

        return $distance->toBigRational()->dividedBy(BigDecimal::of($instrument['tick_size']))
            ->multipliedBy(BigDecimal::of($instrument['tick_value_loss']));
    }

    /** @return array{requested: null, rounded: null, reason: string, estimated_loss: null} */
    private function rejected(string $reason): array
    {
        return ['requested' => null, 'rounded' => null, 'reason' => $reason, 'estimated_loss' => null];
    }
}
