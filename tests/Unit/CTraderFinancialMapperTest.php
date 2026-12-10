<?php

namespace Tests\Unit;

use App\Trading\CTrader\FinancialDealMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CTraderFinancialMapperTest extends TestCase
{
    public function test_fill_commission_is_counted_once_and_close_components_use_their_own_scale(): void
    {
        $mapped = (new FinancialDealMapper)->deal($this->deal([
            'commission' => '-12345678901234567', 'moneyDigits' => 8,
            'closePositionDetail' => ['grossProfit' => 12345, 'swap' => -234, 'commission' => -999999, 'pnlConversionFee' => 25, 'moneyDigits' => 2],
        ]), 'USD', 'EURUSD');

        $this->assertTrue($mapped['complete']);
        $this->assertSame('deal:9007199254740993', $mapped['row']['external_id']);
        $this->assertSame('close', $mapped['row']['kind']);
        $this->assertSame('-123456789.01234567', $mapped['row']['commission']);
        $this->assertSame('123.45', $mapped['row']['gross_profit']);
        $this->assertSame('-2.34', $mapped['row']['swap']);
        $this->assertSame('-0.25', $mapped['row']['fee']);
        $this->assertSame('1000.01', $mapped['row']['volume']);
        $this->assertSame('broker_units', $mapped['row']['volume_unit']);
        $this->assertSame('1.2345678901', $mapped['row']['price']);
        $this->assertSame('2026-12-01T10:00:00.123Z', $mapped['row']['occurred_at']);
        $this->assertSame(1796119200124, $mapped['row']['source_revision']);
    }

    public function test_open_fill_and_rebates_preserve_signed_cash_movements(): void
    {
        $mapped = (new FinancialDealMapper)->deal($this->deal(['commission' => 123, 'moneyDigits' => 2]), 'USD');
        $this->assertTrue($mapped['complete']);
        $this->assertSame('open', $mapped['row']['kind']);
        $this->assertSame('1.23', $mapped['row']['commission']);
        $this->assertSame('0', $mapped['row']['gross_profit']);
        $this->assertSame('0', $mapped['row']['swap']);
        $this->assertSame('0', $mapped['row']['fee']);
        $this->assertNull($mapped['row']['symbol']);

        $mapped = (new FinancialDealMapper)->deal($this->deal(['closePositionDetail' => ['grossProfit' => 0, 'swap' => 0, 'pnlConversionFee' => -10, 'moneyDigits' => 2]]), 'USD');
        $this->assertSame('0.1', $mapped['row']['fee']);
    }

    #[DataProvider('missingComponents')]
    public function test_missing_monetary_components_are_marked_incomplete(array $overrides): void
    {
        $mapped = (new FinancialDealMapper)->deal($this->deal($overrides), 'USD');
        $this->assertFalse($mapped['complete']);
        $this->assertFalse($mapped['row']['costs_complete']);
        $this->assertSame('missing_cost_components', $mapped['reason']);
    }

    public static function missingComponents(): array
    {
        return [
            'commission absent' => [['commission' => null]],
            'top scale absent' => [['moneyDigits' => null]],
            'commission float' => [['commission' => -1.5]],
            'commission above signed protocol range' => [['commission' => '9223372036854775808', 'moneyDigits' => 8]],
            'commission below signed protocol range' => [['commission' => '-9223372036854775809', 'moneyDigits' => 8]],
            'swap absent' => [['closePositionDetail' => ['grossProfit' => 100, 'pnlConversionFee' => 0, 'moneyDigits' => 2]]],
            'conversion fee absent' => [['closePositionDetail' => ['grossProfit' => 100, 'swap' => 0, 'moneyDigits' => 2]]],
        ];
    }

    #[DataProvider('unknownGrossProfit')]
    public function test_a_close_without_verified_gross_profit_is_skipped_instead_of_inventing_a_flat_result(array $detail): void
    {
        $mapped = (new FinancialDealMapper)->deal($this->deal(['closePositionDetail' => $detail]), 'USD');
        $this->assertSame(['row' => null, 'complete' => false, 'reason' => 'missing_gross_profit'], $mapped);
    }

    public static function unknownGrossProfit(): array
    {
        return [
            'absent' => [['swap' => 0, 'pnlConversionFee' => 0, 'moneyDigits' => 2]],
            'null' => [['grossProfit' => null, 'moneyDigits' => 2]],
            'float' => [['grossProfit' => 1.25, 'moneyDigits' => 2]],
            'noninteger' => [['grossProfit' => '1e3', 'moneyDigits' => 2]],
            'missing scale' => [['grossProfit' => 100, 'swap' => 0, 'pnlConversionFee' => 0]],
            'unsupported scale' => [['grossProfit' => 100, 'moneyDigits' => 9]],
            'outside signed protocol range' => [['grossProfit' => '9223372036854775808', 'moneyDigits' => 8]],
        ];
    }

    public function test_rejected_unfilled_deals_are_ignored_but_unknown_status_or_invalid_fill_is_not_certified(): void
    {
        $mapper = new FinancialDealMapper;
        $this->assertSame(['row' => null, 'complete' => true, 'reason' => null], $mapper->deal(['dealStatus' => 4, 'filledVolume' => 0], 'USD'));
        $this->assertFalse($mapper->deal(['dealStatus' => 4], 'USD')['complete']);
        foreach ([['dealStatus' => 4, 'filledVolume' => 1], ['dealStatus' => 999], ['filledVolume' => 100002], ['dealId' => 9007199254740992.0], ['utcLastUpdateTimestamp' => false]] as $override) {
            $mapped = $mapper->deal($this->deal($override), 'USD');
            $this->assertFalse($mapped['complete']);
            $this->assertNull($mapped['row']);
        }
    }

    public function test_partial_fill_keeps_stable_identity_and_broker_revision(): void
    {
        $mapper = new FinancialDealMapper;
        $partial = $mapper->deal($this->deal(['dealStatus' => 3, 'filledVolume' => 50000]), 'USD');
        $final = $mapper->deal($this->deal(['utcLastUpdateTimestamp' => 1796119200125]), 'USD');
        $this->assertSame($partial['row']['external_id'], $final['row']['external_id']);
        $this->assertSame('500', $partial['row']['volume']);
        $this->assertGreaterThan($partial['row']['source_revision'], $final['row']['source_revision']);
    }

    public function test_capital_transfers_have_separate_id_namespace_and_do_not_create_trading_profit(): void
    {
        $mapper = new FinancialDealMapper;
        $raw = ['operationType' => 0, 'balanceHistoryId' => '9007199254740993', 'changeBalanceTimestamp' => 1796119200123, 'delta' => '12345678901234567', 'moneyDigits' => 8];
        $deposit = $mapper->cashflow($raw, 'USD');
        $this->assertTrue($deposit['complete']);
        $this->assertSame('cashflow:9007199254740993', $deposit['row']['external_id']);
        $this->assertSame('123456789.01234567', $deposit['row']['cashflow']);
        $this->assertSame('0', $deposit['row']['gross_profit']);
        $this->assertNull($deposit['row']['source_revision']);
        foreach ([1, 37] as $operation) {
            $withdrawal = $mapper->cashflow([...$raw, 'operationType' => $operation, 'delta' => 1234, 'moneyDigits' => 2], 'USD');
            $this->assertSame('-12.34', $withdrawal['row']['cashflow']);
        }
        foreach ([['delta' => null], ['delta' => 0.01], ['moneyDigits' => null], ['delta' => '9223372036854775808']] as $override) {
            $this->assertSame(['row' => null, 'complete' => false, 'reason' => 'missing_cashflow_components'], $mapper->cashflow([...$raw, ...$override], 'USD'));
        }
        $this->assertFalse($mapper->cashflow([...$raw, 'delta' => -1], 'USD')['complete']);
        $unsupported = $mapper->cashflow([...$raw, 'operationType' => 19], 'USD');
        $this->assertSame('unsupported_balance_operation', $unsupported['reason']);
        $this->assertNull($unsupported['row']);
    }

    private function deal(array $overrides = []): array
    {
        return [...['dealId' => '9007199254740993', 'orderId' => 20, 'positionId' => 30, 'symbolId' => 1, 'volume' => 100001, 'filledVolume' => 100001,
            'createTimestamp' => 1796119200120, 'executionTimestamp' => 1796119200123, 'utcLastUpdateTimestamp' => 1796119200124,
            'tradeSide' => 1, 'dealStatus' => 2, 'commission' => -200, 'moneyDigits' => 2, 'executionPrice' => 1.2345678901], ...$overrides];
    }
}
