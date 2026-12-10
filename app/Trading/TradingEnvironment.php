<?php

namespace App\Trading;

use App\Models\TradingAccount;

class TradingEnvironment
{
    public function enabled(string $environment): bool
    {
        return $environment === 'demo' || ($environment === 'live' && config('trading.live_enabled') === true);
    }

    public function forAccount(TradingAccount $account): ?string
    {
        $environment = match ($account->mode) {
            'terminal_demo','ctrader_demo' => 'demo',
            'terminal_live','ctrader_live' => 'live',
            default => null,
        };

        return $environment !== null && $this->enabled($environment) ? $environment : null;
    }

    public function accountAllowed(TradingAccount $account, ?string $environment = null): bool
    {
        $actual = $this->forAccount($account);

        return $actual !== null && ($environment === null || $actual === $environment);
    }
}
