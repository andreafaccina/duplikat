<?php

namespace Tests\Unit;

use App\Trading\VolumeSizer;
use Brick\Math\BigInteger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class VolumeSizerTest extends TestCase
{
    #[DataProvider('microLotExamples')]
    public function test_micro_lot_openings_truncate_before_rounding_down_to_the_step(int $masterMicros, int $multiplierBps, ?int $fixedMicros, int $stepMicros, string $requested, string $rounded): void
    {
        $volume = (new VolumeSizer)->microLots($masterMicros, $multiplierBps, $fixedMicros, $stepMicros);

        $this->assertInstanceOf(BigInteger::class, $volume['requested']);
        $this->assertInstanceOf(BigInteger::class, $volume['rounded']);
        $this->assertSame(['requested' => $requested, 'rounded' => $rounded], array_map(strval(...), $volume));
    }

    public static function microLotExamples(): array
    {
        return [
            'identity volume' => [100000, 10000, null, 10000, '100000', '100000'],
            'fractional ratio before broker step' => [123456, 5000, null, 10000, '61728', '60000'],
            'fraction below one protocol unit' => [1, 9999, null, 1, '0', '0'],
            'candidate below broker step' => [10000, 1, null, 10000, '1', '0'],
            'fixed volume ignores the source ratio' => [999999, 100000, 123456, 10000, '123456', '120000'],
            'smallest fixed volume' => [100000, 10000, 1, 1, '1', '1'],
            'large source retains exact integer precision' => [1000000000000, 100000, null, 3, '10000000000000', '9999999999999'],
        ];
    }

    #[DataProvider('cTraderExamples')]
    public function test_ctrader_openings_keep_native_quantities_exact_before_rounding_down(int $masterUnits, int $multiplierBps, ?int $fixedMicros, int $sourceLotSize, int $targetLotSize, int $stepUnits, string $requested, string $rounded): void
    {
        $volume = (new VolumeSizer)->cTrader($masterUnits, $multiplierBps, $fixedMicros, $sourceLotSize, $targetLotSize, $stepUnits);

        $this->assertInstanceOf(BigInteger::class, $volume['requested']);
        $this->assertInstanceOf(BigInteger::class, $volume['rounded']);
        $this->assertSame(['requested' => $requested, 'rounded' => $rounded], array_map(strval(...), $volume));
    }

    public static function cTraderExamples(): array
    {
        return [
            'same lot sizes' => [1000000, 10000, null, 10000000, 10000000, 1000, '1000000', '1000000'],
            'different source and follower lot sizes' => [1000000, 5000, null, 10000000, 5000000, 1000, '250000', '250000'],
            'fraction of a native unit' => [1, 10000, null, 9, 10, 1, '1', '1'],
            'ratio and native step both truncate' => [1001, 12345, null, 3, 7, 100, '2883', '2800'],
            'fixed lots use the follower contract size' => [999999, 1, 123456, 10000000, 7000000, 1000, '864192', '864000'],
            'fixed lots can contain fractional native units' => [1000, 99999, 1, 10000000, 3333333, 2, '3', '2'],
            'native precision includes fractions of a micro lot' => [300001, 10000, null, 3000000, 3000000, 1, '300001', '300001'],
            'intermediate native result exceeds machine integers' => [1000000000000, 100000, null, 1, 1000000000000, 1, '10000000000000000000000000', '10000000000000000000000000'],
        ];
    }
}
