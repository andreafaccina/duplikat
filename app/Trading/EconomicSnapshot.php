<?php

namespace App\Trading;

use App\Models\TradingAccount;
use Carbon\CarbonImmutable;
use Throwable;

class EconomicSnapshot
{
    public const MAX_AGE_SECONDS = 30;

    public function __construct(private RiskSettings $settings) {}

    /** @return array<string, mixed>|null */
    public function terminal(TradingAccount $account, array $state, CarbonImmutable $observedAt): ?array
    {
        $economics = $state['economics'] ?? null;
        if (! is_array($economics) || ! ($state['connected'] ?? false)) {
            return null;
        }
        $snapshot = ['source' => 'terminal_broker', 'account_id' => (string) $account->id,
            'currency' => $state['currency'], 'observed_at' => $observedAt->toISOString(), ...$economics];

        return $this->valid($account, $snapshot) ? $snapshot : null;
    }

    /** Broker snapshots are identity-bound and expire independently of configuration versions. */
    public function valid(TradingAccount $account, mixed $snapshot): bool
    {
        if (! is_array($snapshot) || ($snapshot['account_id'] ?? null) !== (string) $account->id
            || ($snapshot['currency'] ?? null) !== $account->currency
            || ! in_array([$account->platform, $account->mode, $snapshot['source'] ?? null], [
                ['mt4', 'terminal_demo', 'terminal_broker'], ['mt5', 'terminal_demo', 'terminal_broker'],
                ['ctrader', 'ctrader_demo', 'ctrader_broker'],
                ['mt4', 'terminal_live', 'terminal_broker'], ['mt5', 'terminal_live', 'terminal_broker'], ['ctrader', 'ctrader_live', 'ctrader_broker'],
            ], true) || ! app(TradingEnvironment::class)->accountAllowed($account) || ! $this->fresh($snapshot['observed_at'] ?? null)) {
            return false;
        }
        foreach (['balance', 'equity', 'unrealized_pnl'] as $field) {
            if (! $this->settings->validAmount($snapshot[$field] ?? null, signed: true)) {
                return false;
            }
        }
        foreach (['margin_used', 'free_margin'] as $field) {
            if (! array_key_exists($field, $snapshot) || ($snapshot[$field] !== null
                && ! $this->settings->validAmount($snapshot[$field], signed: $field === 'free_margin'))) {
                return false;
            }
        }

        return true;
    }

    public function fresh(mixed $value): bool
    {
        if (! is_string($value) || strlen($value) > 40 || preg_match('/^\d{4}-\d{2}-\d{2}T/', $value) !== 1) {
            return false;
        }
        try {
            $time = CarbonImmutable::parse($value);

            return $time->gte(now()->subSeconds(self::MAX_AGE_SECONDS)) && $time->lte(now()->addSeconds(5));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The account snapshot timestamp also bounds the broker quote/tick-value in the same terminal exchange.
     *
     * @return array<string, mixed>|null
     */
    public function terminalInstrument(array $symbol, CarbonImmutable $observedAt): ?array
    {
        return is_array($symbol['economics'] ?? null)
            ? [...$symbol['economics'], 'source' => 'terminal_broker', 'observed_at' => $observedAt->toISOString()] : null;
    }
}
