<?php

namespace Tests\Unit;

use App\Trading\RiskVolumeSizer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class RiskVolumeSizerTest extends TestCase
{
    public function test_equity_ratio_uses_native_contract_conversion_and_multiplier_before_any_truncation(): void
    {
        $result = (new RiskVolumeSizer)->equity(99999, 12345, 10000000, 25000000, 7000, '30000.00000001', '10000.00000002');

        $this->assertSame('102873', (string) $result['requested']);
        $this->assertSame('98000', (string) $result['rounded']);
    }

    public function test_risk_percent_accepts_exact_rational_tick_risk_without_intermediate_decimal_rounding(): void
    {
        $result = (new RiskVolumeSizer)->percent('10000.00000001', 100, '100/3', 1000000, 10000);

        $this->assertSame('3000000', (string) $result['requested']);
        $this->assertSame('3000000', (string) $result['rounded']);
    }

    public function test_amounts_larger_than_native_integer_remain_arbitrary_precision(): void
    {
        $result = (new RiskVolumeSizer)->percent('99999999999999.99999999', 10000, '0.00000001', 1000000000000, 1);

        $this->assertSame('9999999999999999999999000000000000', (string) $result['requested']);
        $this->assertSame((string) $result['requested'], (string) $result['rounded']);
    }

    public function test_sub_step_risk_volume_is_zero_without_upward_rounding(): void
    {
        $result = (new RiskVolumeSizer)->percent('1', 1, '1000', 1000000, 10000);

        $this->assertSame('0', (string) $result['requested']);
        $this->assertSame('0', (string) $result['rounded']);
    }

    public function test_non_positive_equity_cannot_size_an_order(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new RiskVolumeSizer)->equity(1, 10000, 1000000, 1000000, 1, '0', '100');
    }
}
