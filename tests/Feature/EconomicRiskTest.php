<?php

namespace Tests\Feature;

use App\Models\CopyRule;
use App\Models\TradingAccount;
use App\Trading\EconomicRisk;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EconomicRiskTest extends TestCase
{
    public function test_equity_sizing_requires_two_fresh_same_currency_broker_snapshots(): void
    {
        $this->freezeTime();
        [$rule, $master, $follower] = $this->scenario(['mode' => 'equity_proportional']);
        $result = $this->sized($rule, $master, $follower);

        $this->assertNull($result['reason']);
        $this->assertSame('50000', (string) $result['rounded']);
        $follower->currency = 'USD';
        $follower->economic_snapshot = [...$follower->economic_snapshot, 'currency' => 'USD'];
        $this->assertSame('risk_currency_conversion_unavailable', $this->sized($rule, $master, $follower)['reason']);
        $follower->currency = 'EUR';
        $follower->economic_snapshot = null;
        $this->assertSame('risk_snapshot_unavailable', $this->sized($rule, $master, $follower)['reason']);
    }

    public function test_percent_risk_uses_follower_quote_and_stop_and_rounds_down(): void
    {
        $this->freezeTime();
        [$rule, $master, $follower] = $this->scenario(['mode' => 'risk_percent', 'risk_bps' => 100]);
        $result = $this->sized($rule, $master, $follower, $this->instrument());

        $this->assertNull($result['reason']);
        $this->assertSame('490000', (string) $result['rounded']);
        $this->assertSame('49.98000000', $result['estimated_loss']);
        $this->assertNull($this->sized($rule, $master, $follower, $this->instrument(), side: 'sell', stop: '1.102')['reason']);
        $this->assertSame('risk_stop_loss_required', $this->sized($rule, $master, $follower, $this->instrument(), stop: '0')['reason']);
        $this->assertSame('risk_stop_loss_invalid', $this->sized($rule, $master, $follower, $this->instrument(), stop: '1.10001')['reason']);
    }

    #[DataProvider('invalidSnapshots')]
    public function test_unverified_stale_or_malformed_snapshots_fail_closed(array $changes): void
    {
        $this->freezeTime();
        [$rule, $master, $follower] = $this->scenario(['mode' => 'equity_proportional']);
        $follower->economic_snapshot = [...$follower->economic_snapshot, ...$changes];

        $this->assertSame('risk_snapshot_unavailable', $this->sized($rule, $master, $follower)['reason']);
    }

    public static function invalidSnapshots(): array
    {
        return ['old' => [['observed_at' => '2020-01-01T00:00:00Z']], 'future' => [['observed_at' => '2099-01-01T00:00:00Z']],
            'foreign account' => [['account_id' => '999']], 'wrong source' => [['source' => 'user']],
            'float equity' => [['equity' => 5000.0]], 'malformed timestamp' => [['observed_at' => 'tomorrow']],
            'wrong currency' => [['currency' => 'USD']], 'negative margin' => [['margin_used' => '-1']]];
    }

    public function test_current_margin_and_floating_loss_thresholds_are_exact_and_optional(): void
    {
        $this->freezeTime();
        [$rule, $master, $follower] = $this->scenario();
        foreach ([['min_free_margin' => '4900.00000001', 'reason' => 'min_free_margin_breached'],
            ['min_margin_level_bps' => 500001, 'reason' => 'min_margin_level_breached'],
            ['max_floating_loss' => '99.99999999', 'reason' => 'max_floating_loss_exceeded']] as $case) {
            $reason = $case['reason'];
            unset($case['reason']);
            $follower->risk_limits = ['currency' => 'EUR', ...$case];
            $this->assertSame($reason, $this->sized($rule, $master, $follower)['reason']);
        }
        $follower->risk_limits = ['currency' => 'EUR', 'min_free_margin' => '4900', 'min_margin_level_bps' => 500000, 'max_floating_loss' => '100'];
        $this->assertNull($this->sized($rule, $master, $follower)['reason']);
        $follower->economic_snapshot = [...$follower->economic_snapshot, 'margin_used' => null];
        $this->assertSame('risk_margin_unavailable', $this->sized($rule, $master, $follower)['reason']);
    }

    public function test_trade_monetary_cap_requires_stop_and_verified_economics_even_in_fixed_mode(): void
    {
        $this->freezeTime();
        [$rule, $master, $follower] = $this->scenario();
        $rule->fixed_volume_micros = 1000000;
        $follower->risk_limits = ['currency' => 'EUR', 'max_trade_risk' => '101.99999999'];

        $this->assertSame('risk_symbol_economics_unavailable', $this->sized($rule, $master, $follower)['reason']);
        $this->assertSame('max_trade_risk_exceeded', $this->sized($rule, $master, $follower, $this->instrument())['reason']);
        $follower->risk_limits = ['currency' => 'EUR', 'max_trade_risk' => '102'];
        $this->assertNull($this->sized($rule, $master, $follower, $this->instrument())['reason']);
        $follower->platform = 'ctrader';
        $follower->mode = 'ctrader_demo';
        $follower->economic_snapshot = [...$follower->economic_snapshot, 'source' => 'ctrader_broker'];
        $this->assertSame('risk_symbol_economics_unavailable', $this->sized($rule, $master, $follower, $this->instrument())['reason']);
    }

    public function test_legacy_sizing_requires_no_economic_snapshot_and_corrupt_opt_in_configuration_never_falls_back(): void
    {
        [$rule, $master, $follower] = $this->scenario();
        $follower->economic_snapshot = null;
        $rule->fixed_volume_micros = 123456;
        $this->assertSame('120000', (string) $this->sized($rule, $master, $follower)['rounded']);
        $follower->setRawAttributes([...$follower->getAttributes(), 'risk_limits' => '{broken']);
        $this->assertSame('risk_configuration_invalid', $this->sized($rule, $master, $follower)['reason']);
    }

    private function scenario(?array $policy = null): array
    {
        $master = new TradingAccount(['platform' => 'mt5', 'mode' => 'terminal_demo', 'currency' => 'EUR']);
        $master->id = 1;
        $follower = new TradingAccount(['platform' => 'mt5', 'mode' => 'terminal_demo', 'currency' => 'EUR']);
        $follower->id = 2;
        foreach ([$master, $follower] as $account) {
            $account->economic_snapshot = ['source' => 'terminal_broker', 'account_id' => (string) $account->id,
                'currency' => 'EUR', 'observed_at' => now()->toISOString(), 'balance' => '5100',
                'equity' => $account->id === 1 ? '10000' : '5000', 'margin_used' => '100', 'free_margin' => '4900', 'unrealized_pnl' => '-100'];
        }

        return [new CopyRule(['multiplier_bps' => 10000, 'risk_policy' => $policy]), $master, $follower];
    }

    private function instrument(): array
    {
        return ['source' => 'terminal_broker', 'observed_at' => now()->toISOString(), 'currency' => 'EUR', 'linear' => true,
            'tick_size' => '0.00001', 'tick_value_loss' => '1', 'bid' => '1.10000', 'ask' => '1.10002'];
    }

    private function sized(CopyRule $rule, TradingAccount $master, TradingAccount $follower, ?array $instrument = null,
        string $side = 'buy', string $stop = '1.09900'): array
    {
        return app(EconomicRisk::class)->opening($rule, $master, $follower, 100000, 1000000, 1000000, 10000, $instrument, $side, $stop);
    }
}
