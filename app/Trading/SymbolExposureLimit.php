<?php

namespace App\Trading;

use App\Models\TradingAccount;
use Closure;

class SymbolExposureLimit
{
    /** @param Closure(int): int $occupied Receives the remaining budget; may stop after exceeding it. */
    public function rejection(TradingAccount $account, int $openingMicros, Closure $occupied): ?string
    {
        $maximum = $account->getAttributes()['max_symbol_exposure_micros'] ?? null;
        if ($maximum === null) {
            return null;
        }
        if ((! is_int($maximum) && (! is_string($maximum) || preg_match('/^[1-9][0-9]{0,9}$/D', $maximum) !== 1))
            || $maximum < 10000 || $maximum > 1000000000) {
            return 'symbol_exposure_limit_invalid';
        }
        $budget = (int) $maximum - $openingMicros;

        return $budget < 0 || $occupied($budget) > $budget ? 'max_symbol_exposure_exceeded' : null;
    }
}
