<?php

namespace App\Trading;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use InvalidArgumentException;

class RiskVolumeSizer
{
    /** @return array{requested: BigInteger, rounded: BigInteger} */
    public function equity(int $masterUnits, int $bps, int $sourceUnitsPerLot, int $targetUnitsPerLot, int $step,
        string $masterEquity, string $followerEquity): array
    {
        if ($masterUnits <= 0 || $bps <= 0 || $sourceUnitsPerLot <= 0 || $targetUnitsPerLot <= 0 || $step <= 0
            || ! BigDecimal::of($masterEquity)->isPositive() || ! BigDecimal::of($followerEquity)->isPositive()) {
            throw new InvalidArgumentException('Positive sizing inputs required.');
        }

        return $this->rounded(BigRational::of($masterUnits)->multipliedBy($bps)->multipliedBy($targetUnitsPerLot)
            ->multipliedBy(BigDecimal::of($followerEquity))->dividedBy($sourceUnitsPerLot)->dividedBy(10000)
            ->dividedBy(BigDecimal::of($masterEquity)), $step);
    }

    /** @return array{requested: BigInteger, rounded: BigInteger} */
    public function percent(string $equity, int $riskBps, string $lossPerLot, int $targetUnitsPerLot, int $step): array
    {
        if ($riskBps <= 0 || $targetUnitsPerLot <= 0 || $step <= 0 || ! BigDecimal::of($equity)->isPositive()
            || ! BigRational::of($lossPerLot)->isPositive()) {
            throw new InvalidArgumentException('Positive risk inputs required.');
        }

        return $this->rounded(BigDecimal::of($equity)->toBigRational()->multipliedBy($riskBps)->multipliedBy($targetUnitsPerLot)
            ->dividedBy(10000)->dividedBy(BigRational::of($lossPerLot)), $step);
    }

    /** @return array{requested: BigInteger, rounded: BigInteger} */
    private function rounded(BigRational $value, int $step): array
    {
        $requested = $value->getNumerator()->quotient($value->getDenominator());

        return ['requested' => $requested, 'rounded' => $requested->quotient($step)->multipliedBy($step)];
    }
}
