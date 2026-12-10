<?php

namespace Tests\Feature;

use App\Models\CopyRule;
use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Trading\MasterSources;
use App\Trading\Terminal\TerminalCoordinator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TerminalLiveEnvironmentTest extends TestCase
{
    use RefreshDatabase;

    private function terminal(): array
    {
        $this->freezeTime();
        $token = 'dt_'.str_repeat('c', 64);
        $link = TerminalLink::factory()->create(['token_hash' => hash('sha256', $token)]);
        $data = ['session_id' => 'live-native-session-1', 'sequence' => 1, 'observed_at' => now()->getTimestampMs(),
            'account' => ['platform' => $link->platform, 'login' => $link->login, 'server' => $link->server, 'demo' => false, 'live_opt_in' => true,
                'hedged' => true, 'connected' => true, 'trade_allowed' => true, 'currency' => 'EUR'], 'symbols' => [], 'positions' => [], 'receipts' => [], 'continuity_ok' => true];

        return [$link, $token, $data];
    }

    public function test_live_is_disabled_by_default_even_with_terminal_opt_in(): void
    {
        [$link,$token,$data] = $this->terminal();
        config(['trading.live_enabled' => false]);
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertForbidden();
        $this->assertSame('terminal_pending', $link->account->fresh()->mode);
        $this->assertDatabaseCount('terminal_snapshots', 0);
    }

    public function test_live_requires_both_explicit_consents_and_becomes_a_pinned_environment(): void
    {
        [$link,$token,$data] = $this->terminal();
        config(['trading.live_enabled' => true]);
        $missing = $data;
        unset($missing['account']['live_opt_in']);
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $missing)->assertUnprocessable();
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertOk();
        $account = $link->account->fresh();
        $this->assertSame('terminal_live', $account->mode);
        $this->assertNotNull(app(MasterSources::class)->terminal($account));
        $data['sequence'] = 2;
        $data['account']['demo'] = true;
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertStatus(409);
        config(['trading.live_enabled' => false]);
        $this->assertNull(app(MasterSources::class)->terminal($account));
    }

    public function test_demo_connections_cannot_silently_switch_to_live(): void
    {
        [$link,$token,$data] = $this->terminal();
        config(['trading.live_enabled' => true]);
        $data['account']['demo'] = true;
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertOk();
        $data['sequence'] = 2;
        $data['account']['demo'] = false;
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertStatus(409);
        $this->assertSame('terminal_demo', $link->account->fresh()->mode);
        $this->assertSame(1, $link->fresh()->last_sequence);
    }

    public function test_coordinator_never_copies_between_demo_and_live_environments(): void
    {
        $this->freezeTime();
        config(['trading.live_enabled' => true]);
        $master = TerminalLink::factory()->online()->create();
        $follower = TerminalLink::factory()->online()->create(['user_id' => $master->user_id]);
        $master->account->update(['mode' => 'terminal_live']);
        $position = ['position_ref' => 'source-1', 'ticket' => '7001', 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000,
            'opened_at' => now()->getTimestampMs(), 'stop_loss' => '0', 'take_profit' => '0', 'magic' => 0, 'comment' => ''];
        $source = TerminalSnapshot::factory()->create(['terminal_link_id' => $master->id, 'positions' => [$position]]);
        $source->update(['account_state' => [...$source->account_state, 'demo' => false, 'live_opt_in' => true]]);
        $target = TerminalSnapshot::factory()->create(['terminal_link_id' => $follower->id]);
        CopyRule::create(['user_id' => $master->user_id, 'master_account_id' => $master->trading_account_id,
            'follower_account_id' => $follower->trading_account_id, 'symbols' => ['EURUSD'], 'multiplier_bps' => 10000]);

        app(TerminalCoordinator::class)->reconcile($master->user_id);
        $this->assertDatabaseCount('terminal_commands', 0);

        $follower->account->update(['mode' => 'terminal_live']);
        $target->update(['account_state' => [...$target->account_state, 'demo' => false, 'live_opt_in' => true]]);
        app(TerminalCoordinator::class)->reconcile($master->user_id);
        $this->assertDatabaseHas('terminal_commands', ['terminal_link_id' => $follower->id, 'kind' => 'open', 'status' => 'queued']);
        $this->assertDatabaseCount('billing_usages', 0);
    }
}
