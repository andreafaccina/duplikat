<?php

namespace App\Trading;

use App\Models\TradingAccount;
use Closure;

class PositionLimit
{
    /** @param Closure(int): int $occupied */
    public function rejection(TradingAccount $account, Closure $occupied): ?string
    {
        $maximum = $account->getAttributes()['max_open_positions'] ?? null;
        if ($maximum === null) {
            return null;
        }
        if ((! is_int($maximum) && (! is_string($maximum) || preg_match('/^[1-9][0-9]{0,2}$/D', $maximum) !== 1))
            || $maximum < 1 || $maximum > 200) {
            return 'invalid_position_limit_configuration';
        }

        return $occupied((int) $maximum) >= $maximum ? 'max_open_positions_exceeded' : null;
    }
}
