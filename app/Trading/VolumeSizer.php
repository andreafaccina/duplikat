<?php

namespace App\Trading;

use Brick\Math\BigInteger;

class VolumeSizer
{
    /** @return array{requested: BigInteger, rounded: BigInteger} */
    public function microLots(int $masterMicros, int $multiplierBps, ?int $fixedMicros, int $stepMicros): array
    {
        $requested = $fixedMicros === null
            ? BigInteger::of($masterMicros)->multipliedBy($multiplierBps)->quotient(10000)
            : BigInteger::of($fixedMicros);

        return ['requested' => $requested, 'rounded' => $requested->quotient($stepMicros)->multipliedBy($stepMicros)];
    }

    /** @return array{requested: BigInteger, rounded: BigInteger} */
    public function cTrader(int $masterUnits, int $multiplierBps, ?int $fixedMicros, int $sourceLotSize, int $targetLotSize, int $stepUnits): array
    {
        $requested = $fixedMicros === null
            ? BigInteger::of($masterUnits)->multipliedBy($multiplierBps)->multipliedBy($targetLotSize)
                ->quotient(BigInteger::of(10000)->multipliedBy($sourceLotSize))
            : BigInteger::of($fixedMicros)->multipliedBy($targetLotSize)->quotient(1000000);

        return ['requested' => $requested, 'rounded' => $requested->quotient($stepUnits)->multipliedBy($stepUnits)];
    }
}
