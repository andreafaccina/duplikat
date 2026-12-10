<?php

namespace App\Trading\CTrader;

use App\Models\TradingAccount;
use App\Trading\EconomicSnapshot;
use App\Trading\RiskSettings;
use App\Trading\TradingEnvironment;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;

class EconomicSnapshotRefresh
{
    public function __construct(private EconomicSnapshot $snapshots, private RiskSettings $settings) {}

    /**
     * Opt-in only: the caller has authenticated this account and holds its connection lease.
     * No additional request belongs on the legacy copying path.
     *
     * @param  array<array-key, array<string, mixed>>  $positions  Authoritative reconcile response for this account.
     * @return string|null Rejection code; unavailable data replaces any previous snapshot.
     */
    public function refresh(TradingAccount $account, DemoClientContract $client, array $positions): ?string
    {
        $snapshot = null;
        $reason = 'risk_snapshot_unavailable';
        if ($account->platform === 'ctrader' && app(TradingEnvironment::class)->accountAllowed($account) && $account->broker_account_id
            && count($positions) <= 200) {
            try {
                $identity = ['ctidTraderAccountId' => (int) $account->broker_account_id];
                $observedAt = CarbonImmutable::now();
                $response = $client->request(2121, $identity, 2122);
                $this->assertAccount($account, $response);
                $trader = $response['trader'] ?? [];
                $this->assertAccount($account, $trader);
                $pnl = $client->request(2187, $identity, 2188);
                $this->assertAccount($account, $pnl);
                $assets = $client->request(2112, $identity, 2113);
                $this->assertAccount($account, $assets);
                $snapshot = $this->build($account, $trader, $pnl, $assets, $positions, $observedAt);
                $reason = $snapshot === null ? 'risk_snapshot_unavailable' : null;
            } catch (Throwable) {
                $reason = 'risk_snapshot_unavailable';
            }
        }
        $account->forceFill(['economic_snapshot' => $snapshot])->save();

        return $reason;
    }

    /** @param array<string, mixed> $response */
    private function assertAccount(TradingAccount $account, array $response): void
    {
        if ($this->integer($response['ctidTraderAccountId'] ?? null) !== (string) $account->broker_account_id) {
            throw new RuntimeException('risk_account_response_mismatch');
        }
    }

    /** @return array<string, mixed>|null */
    private function build(TradingAccount $account, array $trader, array $pnl, array $assets, array $positions, CarbonImmutable $observedAt): ?array
    {
        if (! is_array($assets['asset'] ?? null) || count($assets['asset']) > 10000
            || ! is_array($pnl['positionUnrealizedPnL'] ?? null) || count($pnl['positionUnrealizedPnL']) > 200) {
            return null;
        }
        $currency = null;
        $depositId = $this->integer($trader['depositAssetId'] ?? null);
        foreach ($assets['asset'] as $asset) {
            if ($depositId !== null && $this->integer($asset['assetId'] ?? null) === $depositId) {
                if ($currency !== null) {
                    return null;
                }
                $currency = $asset['name'] ?? null;
            }
        }
        if ($currency !== $account->currency) {
            return null;
        }
        $digits = $this->digits($trader['moneyDigits'] ?? null);
        $pnlDigits = $this->digits($pnl['moneyDigits'] ?? null);
        $balance = $this->money($trader['balance'] ?? null, $digits);
        if ($balance === null || $pnlDigits === null) {
            return null;
        }
        foreach (['managerBonus', 'ibBonus', 'nonWithdrawableBonus'] as $field) {
            if (isset($trader[$field]) && $this->integer($trader[$field]) !== '0') {
                return null;
            }
        }
        $identifiers = [];
        $margin = BigDecimal::of(0);
        $marginAvailable = $positions === [] || in_array($trader['totalMarginCalculationType'] ?? null, [1, '1', 'SUM'], true);
        foreach ($positions as $position) {
            $id = $this->integer($position['positionId'] ?? null);
            if ($id === null || isset($identifiers[$id])) {
                return null;
            }
            $identifiers[$id] = false;
            $used = $this->money($position['usedMargin'] ?? null, $this->digits($position['moneyDigits'] ?? null));
            if ($used === null || $used->isNegative()) {
                $marginAvailable = false;
            } else {
                $margin = $margin->plus($used);
            }
        }
        $unrealized = BigDecimal::of(0);
        foreach ($pnl['positionUnrealizedPnL'] as $position) {
            $id = $this->integer($position['positionId'] ?? null);
            $net = $this->money($position['netUnrealizedPnL'] ?? null, $pnlDigits);
            if ($id === null || ! array_key_exists($id, $identifiers) || $identifiers[$id] || $net === null) {
                return null;
            }
            $identifiers[$id] = true;
            $unrealized = $unrealized->plus($net);
        }
        if (in_array(false, $identifiers, true)) {
            return null;
        }
        $equity = $balance->plus($unrealized);
        $snapshot = ['source' => 'ctrader_broker', 'account_id' => (string) $account->id, 'currency' => $currency,
            'observed_at' => $observedAt->toISOString(), 'balance' => (string) $balance, 'equity' => (string) $equity,
            'margin_used' => $marginAvailable ? (string) $margin : null,
            'free_margin' => $marginAvailable ? (string) $equity->minus($margin) : null, 'unrealized_pnl' => (string) $unrealized];

        return $this->snapshots->valid($account, $snapshot) ? $snapshot : null;
    }

    private function digits(mixed $value): ?int
    {
        $integer = $this->integer($value);

        return $integer !== null && strlen($integer) === 1 && $integer >= 0 && $integer <= 8 ? (int) $integer : null;
    }

    private function integer(mixed $value): ?string
    {
        return (is_int($value) || is_string($value)) && preg_match('/^-?(0|[1-9][0-9]{0,18})$/D', (string) $value) === 1 ? (string) $value : null;
    }

    private function money(mixed $value, ?int $digits): ?BigDecimal
    {
        $integer = $this->integer($value);
        if ($integer === null || $digits === null) {
            return null;
        }
        $amount = BigDecimal::ofUnscaledValue($integer, $digits);

        return $this->settings->validAmount((string) $amount, signed: true) ? $amount : null;
    }
}
