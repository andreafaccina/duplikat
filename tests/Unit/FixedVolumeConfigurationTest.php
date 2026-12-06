<?php

namespace Tests\Unit;

use App\Models\CopyRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FixedVolumeConfigurationTest extends TestCase
{
    #[DataProvider('sizingConfigurations')]
    public function test_fixed_and_legacy_sizing_accept_only_bounded_integers(mixed $fixed, mixed $multiplier, bool $valid): void
    {
        $rule = (new CopyRule)->setRawAttributes(['fixed_volume_micros' => $fixed, 'multiplier_bps' => $multiplier]);

        $this->assertSame($valid, $rule->hasValidVolumeSizing());
    }

    public static function sizingConfigurations(): array
    {
        return [
            'legacy' => [null, 10000, true],
            'legacy_pdo_string' => [null, '10000', true],
            'legacy_zero' => [null, 0, false],
            'legacy_overflow' => [null, 100001, false],
            'legacy_fraction' => [null, 10000.5, false],
            'fixed_minimum' => [1, 0, true],
            'fixed_maximum' => [100000000, 1000000000, true],
            'fixed_pdo_string' => ['150000', 5000, true],
            'fixed_zero' => [0, 10000, false],
            'fixed_negative' => [-1, 10000, false],
            'fixed_overflow' => ['999999999999999999999999', 10000, false],
            'fixed_over_maximum' => [100000001, 10000, false],
            'fixed_fraction' => [150000.5, 10000, false],
            'fixed_fraction_string' => ['150000.5', 10000, false],
            'fixed_boolean' => [true, 10000, false],
        ];
    }
}
