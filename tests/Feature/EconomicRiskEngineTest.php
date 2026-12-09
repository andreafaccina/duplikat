<?php

namespace Tests\Feature;

use App\Models\CopyRule;
use App\Models\TerminalCommand;
use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Trading\Terminal\TerminalCoordinator;
use App\Trading\Terminal\TerminalDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EconomicRiskEngineTest extends TestCase
{
    use RefreshDatabase;

    private function economics(TerminalLink $link, string $equity): array
    {
        return ['source' => 'terminal_broker', 'account_id' => (string) $link->trading_account_id, 'currency' => 'EUR',
            'balance' => $equity, 'equity' => $equity, 'margin_used' => '100', 'free_margin' => '9000', 'unrealized_pnl' => '0', 'observed_at' => now()->toISOString()];
    }

    private function scenario(array $policy): array
    {
        $this->freezeTime();
        $master = TerminalLink::factory()->online()->create();
        $follower = TerminalLink::factory()->online()->create(['user_id' => $master->user_id]);
        $master->account->forceFill(['economic_snapshot' => $this->economics($master, '10000')])->save();
        $follower->account->forceFill(['economic_snapshot' => $this->economics($follower, '20000')])->save();
        TerminalSnapshot::factory()->create(['terminal_link_id' => $master->id, 'positions' => [
            ['position_ref' => 'risk-source', 'ticket' => '7001', 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000,
                'opened_at' => now()->subSecond()->getTimestampMs(), 'stop_loss' => '1.09', 'take_profit' => '0', 'magic' => 0, 'comment' => ''],
        ]]);
        $snapshot = TerminalSnapshot::factory()->create(['terminal_link_id' => $follower->id]);
        $symbols = $snapshot->symbols;
        $symbols[0]['economics'] = ['currency' => 'EUR', 'linear' => true, 'tick_size' => '0.0001', 'tick_value_loss' => '10', 'bid' => '1.1000', 'ask' => '1.1002'];
        $snapshot->update(['symbols' => $symbols]);
        $rule = CopyRule::create(['user_id' => $master->user_id, 'master_account_id' => $master->trading_account_id,
            'follower_account_id' => $follower->trading_account_id, 'symbols' => ['EURUSD'], 'multiplier_bps' => 5000,
            'risk_policy' => $policy, 'created_at' => now()->subSeconds(5)]);

        return [$master, $follower, $rule];
    }

    public function test_terminal_equity_sizing_is_applied_and_rechecked_before_dispatch(): void
    {
        [$master, $follower] = $this->scenario(['mode' => 'equity_proportional']);
        DB::transaction(fn () => app(TerminalCoordinator::class)->reconcile($master->user_id));
        $this->assertSame(100000, TerminalCommand::sole()->requested_volume_micros);
        $follower->account->forceFill(['economic_snapshot' => $this->economics($follower, '30000')])->save();
        $this->assertNull(DB::transaction(fn () => app(TerminalDelivery::class)->claim($follower)));
        $this->assertDatabaseHas('terminal_commands', ['status' => 'cancelled', 'error_code' => 'configuration_changed']);
        $this->assertDatabaseCount('billing_usage_periods', 0);
    }

    public function test_terminal_risk_percent_uses_follower_equity_quote_and_stop_loss(): void
    {
        [$master, $follower] = $this->scenario(['mode' => 'risk_percent', 'risk_bps' => 100]);
        DB::transaction(fn () => app(TerminalCoordinator::class)->reconcile($master->user_id));
        $this->assertSame(190000, TerminalCommand::sole()->requested_volume_micros);
        $line = DB::transaction(fn () => app(TerminalDelivery::class)->claim($follower));
        $this->assertStringContainsString('|open|EURUSD|buy|190000|', $line);
    }

    public function test_monetary_gate_blocks_before_queueing(): void
    {
        [$master, $follower] = $this->scenario(['mode' => 'equity_proportional']);
        $follower->account->update(['risk_limits' => ['currency' => 'EUR', 'min_free_margin' => '10000']]);
        DB::transaction(fn () => app(TerminalCoordinator::class)->reconcile($master->user_id));
        $this->assertDatabaseCount('terminal_commands', 0);
        $this->assertDatabaseHas('terminal_copies', ['status' => 'ignored']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'terminal.copy_ignored']);
    }

    public function test_extreme_equity_ratio_is_rejected_by_volume_limits_without_integer_overflow(): void
    {
        [$master, $follower] = $this->scenario(['mode' => 'equity_proportional']);
        $master->account->forceFill(['economic_snapshot' => $this->economics($master, '0.00000001')])->save();
        $follower->account->forceFill(['economic_snapshot' => $this->economics($follower, '99999999999999')])->save();
        DB::transaction(fn () => app(TerminalCoordinator::class)->reconcile($master->user_id));
        $this->assertDatabaseCount('terminal_commands', 0);
        $this->assertDatabaseHas('terminal_copies', ['status' => 'ignored']);
        $this->assertDatabaseCount('billing_usage_periods', 0);
    }
}
