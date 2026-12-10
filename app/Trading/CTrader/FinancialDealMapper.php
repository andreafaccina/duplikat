<?php

namespace App\Trading\CTrader;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Throwable;

class FinancialDealMapper
{
    public const MAX_TIMESTAMP = 2147483646000;

    /**
     * Deal commission is a fill cash movement. The close detail commission is an allocation and must not be added again.
     * Source: spotware/openapi-proto-messages OpenApiModelMessages.proto, ProtoOADeal / ProtoOAClosePositionDetail.
     *
     * @return array{row:?array,complete:bool,reason:?string}
     */
    public function deal(array $raw, string $currency, ?string $symbol = null): array
    {
        $status = $raw['dealStatus'] ?? null;
        if (in_array($status, [4, 5, 6, 7, 'REJECTED', 'INTERNALLY_REJECTED', 'ERROR', 'MISSED'], true)) {
            return $this->result(null, in_array($raw['filledVolume'] ?? null, [0, '0'], true), 'rejected_deal_has_fill');
        }
        if (! in_array($status, [2, 3, 'FILLED', 'PARTIALLY_FILLED'], true)) {
            return $this->result(null, false, 'unsupported_deal_status');
        }
        $id = $this->identifier($raw['dealId'] ?? null);
        $order = $this->identifier($raw['orderId'] ?? null);
        $position = $this->identifier($raw['positionId'] ?? null);
        $symbolId = $this->identifier($raw['symbolId'] ?? null);
        $volume = $this->identifier($raw['filledVolume'] ?? null);
        $requested = $this->identifier($raw['volume'] ?? null);
        $timestamp = $this->timestamp($raw['executionTimestamp'] ?? null);
        $created = $this->timestamp($raw['createTimestamp'] ?? null);
        $side = match ($raw['tradeSide'] ?? null) {
            1,'BUY' => 'buy',2,'SELL' => 'sell',default => null
        };
        $revision = array_key_exists('utcLastUpdateTimestamp', $raw) ? $this->timestamp($raw['utcLastUpdateTimestamp']) : null;
        if (! $id || ! $order || ! $position || ! $symbolId || ! $volume || ! $requested || $timestamp === null || $created === null || $created > $timestamp
            || BigInteger::of($volume)->isGreaterThan($requested) || $side === null || preg_match('/^[A-Z]{3}$/D', $currency) !== 1
            || (array_key_exists('utcLastUpdateTimestamp', $raw) && $revision === null)) {
            return $this->result(null, false, 'invalid_deal_identity');
        }
        $closing = array_key_exists('closePositionDetail', $raw) && $raw['closePositionDetail'] !== null;
        if ($closing && ! is_array($raw['closePositionDetail'])) {
            return $this->result(null, false, 'invalid_close_detail');
        }
        $gross = $closing ? $this->money($raw['closePositionDetail']['grossProfit'] ?? null, $raw['closePositionDetail']['moneyDigits'] ?? null) : '0';
        if ($gross === null) {
            return $this->result(null, false, 'missing_gross_profit');
        }
        $row = $this->base('deal:'.$id, $timestamp, $currency);
        $row['kind'] = $closing ? 'close' : 'open';
        $row['gross_profit'] = $gross;
        $row['position_ref'] = $position;
        $row['order_ref'] = $order;
        $row['symbol'] = $symbol !== null && preg_match('/^[A-Za-z0-9_.#-]{1,40}$/D', $symbol) === 1 ? $symbol : null;
        $row['side'] = $side;
        $row['volume'] = (string) BigDecimal::ofUnscaledValue($volume, 2)->strippedOfTrailingZeros();
        $row['volume_unit'] = 'broker_units';
        $row['price'] = $this->price($raw['executionPrice'] ?? null);
        $row['source_revision'] = $revision;
        $commission = $this->money($raw['commission'] ?? null, $raw['moneyDigits'] ?? null);
        $row['commission'] = $commission ?? '0';
        $complete = $commission !== null;
        if ($closing) {
            $detail = $raw['closePositionDetail'];
            foreach (['swap' => 'swap', 'fee' => 'pnlConversionFee'] as $field => $brokerField) {
                $amount = $this->money($detail[$brokerField] ?? null, $detail['moneyDigits'] ?? null);
                $complete = $complete && $amount !== null;
                $row[$field] = $amount === null ? '0' : ($field === 'fee' ? (string) BigDecimal::of($amount)->negated() : $amount);
            }
        }
        $row['costs_complete'] = $complete;

        return $this->result($row, $complete, 'missing_cost_components');
    }

    /** Capital transfers stay separate from trading profit. Other balance operations require an explicit accounting model. */
    public function cashflow(array $raw, string $currency): array
    {
        $operation = $raw['operationType'] ?? null;
        $deposit = in_array($operation, [0, 36, 'BALANCE_DEPOSIT', 'BALANCE_DEPOSIT_TRANSFER'], true);
        $withdraw = in_array($operation, [1, 37, 'BALANCE_WITHDRAW', 'BALANCE_WITHDRAW_TRANSFER'], true);
        if (! $deposit && ! $withdraw) {
            return $this->result(null, false, 'unsupported_balance_operation');
        }
        $id = $this->identifier($raw['balanceHistoryId'] ?? null);
        $timestamp = $this->timestamp($raw['changeBalanceTimestamp'] ?? null);
        if ($id === null || $timestamp === null || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            return $this->result(null, false, 'invalid_cashflow_identity');
        }
        $amount = $this->money($raw['delta'] ?? null, $raw['moneyDigits'] ?? null);
        if ($amount === null) {
            return $this->result(null, false, 'missing_cashflow_components');
        }
        if ($deposit && BigDecimal::of($amount)->isNegative()) {
            return $this->result(null, false, 'invalid_deposit_sign');
        }
        $row = $this->base('cashflow:'.$id, $timestamp, $currency);
        $row['kind'] = 'cashflow';
        $row['cashflow'] = $withdraw ? (string) BigDecimal::of($amount)->abs()->negated() : $amount;

        return $this->result($row, true, 'missing_cashflow_components');
    }

    public function identifier(mixed $value): ?string
    {
        if ((! is_int($value) && ! is_string($value)) || preg_match('/^[1-9][0-9]{0,18}$/D', (string) $value) !== 1
            || BigInteger::of($value)->isGreaterThan((string) PHP_INT_MAX)) {
            return null;
        }

        return (string) $value;
    }

    public function timestamp(mixed $value): ?int
    {
        if ((! is_int($value) && ! is_string($value)) || preg_match('/^(0|[1-9][0-9]{0,12})$/D', (string) $value) !== 1
            || (int) $value > self::MAX_TIMESTAMP) {
            return null;
        }

        return (int) $value;
    }

    public function money(mixed $value, mixed $digits): ?string
    {
        if ((! is_int($value) && ! is_string($value)) || preg_match('/^-?(0|[1-9][0-9]{0,18})$/D', (string) $value) !== 1
            || (! is_int($digits) && ! is_string($digits)) || preg_match('/^[0-8]$/D', (string) $digits) !== 1) {
            return null;
        }
        $integer = BigInteger::of($value);
        if ($integer->isLessThan('-9223372036854775808') || $integer->isGreaterThan('9223372036854775807')) {
            return null;
        }
        $decimal = (string) BigDecimal::ofUnscaledValue((string) $value, (int) $digits)->strippedOfTrailingZeros();

        return preg_match('/^-?[0-9]{1,18}(\.[0-9]{1,8})?$/D', $decimal) === 1 ? $decimal : null;
    }

    private function price(mixed $value): ?string
    {
        if (! is_int($value) && ! is_string($value) && (! is_float($value) || ! is_finite($value))) {
            return null;
        }
        try {
            $decimal = (string) BigDecimal::of(is_float($value) ? json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) : $value)->strippedOfTrailingZeros();

            return preg_match('/^[0-9]{1,18}(\.[0-9]{1,10})?$/D', $decimal) === 1 ? $decimal : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function base(string $id, int $timestamp, string $currency): array
    {
        return ['external_id' => $id, 'occurred_at' => CarbonImmutable::createFromTimestampMs($timestamp, 'UTC')->format('Y-m-d\TH:i:s.v\Z'),
            'kind' => 'open', 'position_ref' => null, 'order_ref' => null, 'symbol' => null, 'side' => null, 'volume' => null, 'volume_unit' => null, 'price' => null,
            'currency' => $currency, 'gross_profit' => '0', 'commission' => '0', 'swap' => '0', 'fee' => '0', 'cashflow' => '0', 'costs_complete' => true,
            'basis' => 'deal_cashflow', 'source_revision' => null];
    }

    private function result(?array $row,bool $complete,string $reason): array
    {
        return ['row' => $row, 'complete' => $complete, 'reason' => $complete ? null : $reason];
    }
}
