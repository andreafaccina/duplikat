<?php

namespace Tests\Feature;

use App\Models\CopyRule;
use App\Models\TerminalCommand;
use App\Models\TerminalLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TerminalBridgeTest extends TestCase
{
    use RefreshDatabase;

    private function terminal(string $platform, string $login): array
    {
        $result = $this->postJson('/api/v1/terminals', ['name' => $platform.' '.$login, 'platform' => $platform, 'login' => $login, 'server' => 'Broker-Demo', 'max_order_micros' => 1000000, 'max_exposure_micros' => 5000000])->assertCreated()->json();

        return ['link' => $result['link'], 'token' => $result['agent_token'], 'sequence' => 0];
    }

    private function position(array $changes = []): array
    {
        return [...['position_ref' => 'source-1', 'ticket' => '7001', 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000,
            'opened_at' => now()->subSecond()->getTimestampMs(), 'stop_loss' => '0', 'take_profit' => '0', 'magic' => 0, 'comment' => ''], ...$changes];
    }

    private function snapshot(array &$terminal, array $positions = [], array $receipts = [], array $changes = []): TestResponse
    {
        $body = [...['session_id' => 'session_terminal_'.$terminal['link']['id'], 'sequence' => ++$terminal['sequence'], 'observed_at' => now()->getTimestampMs(),
            'account' => ['platform' => $terminal['link']['platform'], 'login' => $terminal['link']['login'], 'server' => 'Broker-Demo', 'demo' => true, 'hedged' => true, 'connected' => true, 'trade_allowed' => true, 'currency' => 'EUR'],
            'symbols' => [['name' => 'EURUSD', 'min_lot_micros' => 10000, 'max_lot_micros' => 100000000, 'lot_step_micros' => 10000, 'contract_size' => '100000', 'digits' => 5]],
            'positions' => $positions, 'receipts' => $receipts, 'continuity_ok' => true], ...$changes];

        return $this->withToken($terminal['token'])->postJson('/api/terminal/v1/exchange', $body);
    }

    private function scenario(): array
    {
        $this->freezeTime();
        $this->actingAs(User::factory()->create());
        $master = $this->terminal('mt4', '101');
        $follower = $this->terminal('mt5', '102');
        $this->snapshot($master)->assertOk();
        $this->snapshot($follower)->assertOk();
        $rule = $this->postJson('/api/v1/rules', ['master_account_id' => $master['link']['trading_account_id'], 'follower_account_id' => $follower['link']['trading_account_id'], 'multiplier_bps' => 5000, 'symbols' => ['EURUSD']])->assertCreated()->json();
        $this->travel(2)->seconds();

        return [$master, $follower, $rule];
    }

    private function deliverOpen(array &$master, array &$follower, array $changes = []): array
    {
        $this->snapshot($master, [$this->position($changes)])->assertOk();
        $response = $this->snapshot($follower)->assertOk();
        $fields = explode('|', explode("\n", $response->getContent())[1]);
        $this->assertSame('COMMAND', $fields[0]);
        $this->assertSame('open', $fields[2]);

        return $fields;
    }

    private function followerPosition(array $fields, array $changes = []): array
    {
        return $this->position([...['position_ref' => 'stable-follower-9001', 'ticket' => '9001', 'volume_micros' => (int) $fields[5], 'magic' => (int) $fields[9], 'comment' => 'DK:'.substr($fields[1], 0, 24)], ...$changes]);
    }

    private function receipt(array $fields, string $status = 'filled'): array
    {
        return ['command_id' => $fields[1], 'status' => $status, 'ticket' => $fields[2] === 'open' ? '9001' : $fields[6], 'volume_micros' => (int) $fields[5], 'error_code' => null];
    }

    public function test_mt4_to_mt5_open_is_delivered_once_and_lost_receipt_is_reconciled(): void
    {
        [$master, $follower] = $this->scenario();
        $fields = $this->deliverOpen($master, $follower);
        $this->assertSame('50000', $fields[5]);

        $response = $this->snapshot($follower, [$this->followerPosition($fields)])->assertOk();

        $this->assertStringEndsWith('NONE', $response->getContent());
        $this->assertDatabaseHas('terminal_copies', ['status' => 'open', 'follower_ticket' => '9001', 'follower_initial_volume_micros' => 50000]);
        $this->assertDatabaseHas('terminal_commands', ['command_id' => $fields[1], 'status' => 'filled']);
        $this->assertSame(1, TerminalCommand::where('status', 'filled')->count());
    }

    public function test_partial_close_tracks_stable_follower_ref_after_ticket_replacement_and_full_close_works_paused(): void
    {
        [$master, $follower, $rule] = $this->scenario();
        $open = $this->deliverOpen($master, $follower);
        $position = $this->followerPosition($open);
        $this->snapshot($follower, [$position], [$this->receipt($open)])->assertOk();
        $this->putJson('/api/v1/copy-pause', ['paused' => true])->assertOk();
        CopyRule::findOrFail($rule['id'])->update(['enabled' => false]);
        $this->snapshot($master, [$this->position(['volume_micros' => 50000])])->assertOk();
        $response = $this->snapshot($follower, [$position])->assertOk();
        $close = explode('|', explode("\n", $response->getContent())[1]);
        $this->assertSame('close', $close[2]);
        $this->assertSame('30000', $close[5]);
        $position = [...$position, 'ticket' => '9002', 'volume_micros' => 20000, 'comment' => 'from #9001'];

        $this->snapshot($follower, [$position], [$this->receipt($close)])->assertOk();

        $this->assertDatabaseHas('terminal_copies', ['follower_ticket' => '9002', 'follower_volume_micros' => 20000, 'status' => 'open']);
        $this->snapshot($master)->assertOk();
        $response = $this->snapshot($follower, [$position])->assertOk();
        $final = explode('|', explode("\n", $response->getContent())[1]);
        $this->assertSame('close', $final[2]);
        $this->assertSame('9002', $final[6]);
        $this->snapshot($follower, [], [$this->receipt($final)])->assertOk();
        $this->assertDatabaseHas('terminal_copies', ['status' => 'closed', 'follower_volume_micros' => 0]);
    }

    public function test_partial_unknown_open_is_not_finalized_and_never_resent(): void
    {
        [$master, $follower] = $this->scenario();
        $open = $this->deliverOpen($master, $follower);
        $partial = $this->followerPosition($open, ['volume_micros' => 20000]);

        $response = $this->snapshot($follower, [$partial], [$this->receipt($open, 'unknown')])->assertOk();

        $this->assertStringEndsWith('NONE', $response->getContent());
        $this->assertDatabaseHas('terminal_commands', ['command_id' => $open[1], 'status' => 'unknown']);
        $this->assertDatabaseHas('terminal_copies', ['follower_ticket' => null]);
        $this->snapshot($follower, [$this->followerPosition($open)])->assertOk();
        $this->assertDatabaseHas('terminal_commands', ['command_id' => $open[1], 'status' => 'filled']);
    }

    public function test_magic_collision_with_an_unrelated_trade_is_not_adopted(): void
    {
        [$master, $follower] = $this->scenario();
        $open = $this->deliverOpen($master, $follower);

        $this->snapshot($follower, [$this->followerPosition($open, ['comment' => 'some other EA'])], [$this->receipt($open, 'unknown')])->assertOk();

        $this->assertDatabaseHas('terminal_commands', ['command_id' => $open[1], 'status' => 'unknown']);
        $this->assertDatabaseHas('terminal_copies', ['follower_ticket' => null]);
        $this->snapshot($master)->assertOk();
        $response = $this->snapshot($follower, [$this->followerPosition($open, ['comment' => 'some other EA'])])->assertOk();
        $this->assertStringEndsWith('NONE', $response->getContent());
    }

    public function test_filled_open_already_closed_before_snapshot_does_not_remain_unknown(): void
    {
        [$master, $follower] = $this->scenario();
        $open = $this->deliverOpen($master, $follower);

        $this->snapshot($follower, [], [$this->receipt($open)])->assertOk();

        $this->assertDatabaseHas('terminal_commands', ['command_id' => $open[1], 'status' => 'filled']);
        $this->assertDatabaseHas('terminal_copies', ['status' => 'closed', 'follower_initial_volume_micros' => 50000, 'follower_volume_micros' => 0]);
    }

    public function test_filled_receipt_preserves_executed_volume_after_an_early_manual_reduction(): void
    {
        [$master, $follower] = $this->scenario();
        $open = $this->deliverOpen($master, $follower);
        $position = $this->followerPosition($open, ['volume_micros' => 20000]);

        $this->snapshot($follower, [$position], [$this->receipt($open)])->assertOk();

        $this->assertDatabaseHas('terminal_copies', ['follower_initial_volume_micros' => 50000, 'follower_volume_micros' => 20000]);
        $this->snapshot($master, [$this->position(['volume_micros' => 50000])])->assertOk();
        $response = $this->snapshot($follower, [$position])->assertOk();
        $this->assertStringEndsWith('NONE', $response->getContent());
    }

    public function test_partial_close_below_broker_minimum_closes_the_remainder_instead_of_leaving_dust(): void
    {
        [$master, $follower] = $this->scenario();
        $open = $this->deliverOpen($master, $follower);
        $position = $this->followerPosition($open);
        $this->snapshot($follower, [$position], [$this->receipt($open)])->assertOk();
        $this->snapshot($master, [$this->position(['volume_micros' => 25000])])->assertOk();
        $spec = [['name' => 'EURUSD', 'min_lot_micros' => 20000, 'max_lot_micros' => 100000000, 'lot_step_micros' => 10000, 'contract_size' => '100000', 'digits' => 5]];

        $response = $this->snapshot($follower, [$position], [], ['symbols' => $spec])->assertOk();

        $close = explode('|', explode("\n", $response->getContent())[1]);
        $this->assertSame('close', $close[2]);
        $this->assertSame('50000', $close[5]);
    }

    public function test_manual_exposure_blocks_a_new_copy_above_total_limit(): void
    {
        [$master, $follower] = $this->scenario();
        $link = TerminalLink::findOrFail($follower['link']['id']);
        $link->account->update(['max_exposure_micros' => 100000]);
        $manual = $this->position(['position_ref' => 'manual-1', 'ticket' => '8001']);
        $this->snapshot($follower, [$manual])->assertOk();

        $this->snapshot($master, [$this->position()])->assertOk();
        $response = $this->snapshot($follower, [$manual])->assertOk();

        $this->assertStringEndsWith('NONE', $response->getContent());
        $this->assertDatabaseHas('terminal_copies', ['status' => 'ignored']);
        $this->assertDatabaseMissing('terminal_commands', ['status' => 'dispatched']);
    }

    public function test_missing_continuity_blocks_destructive_close_and_stale_master_does_not_authorize_open(): void
    {
        [$master, $follower] = $this->scenario();
        $open = $this->deliverOpen($master, $follower);
        $position = $this->followerPosition($open);
        $this->snapshot($follower, [$position], [$this->receipt($open)])->assertOk();

        $this->snapshot($master, [], [], ['continuity_ok' => false])->assertOk();
        $response = $this->snapshot($follower, [$position])->assertOk();

        $this->assertStringEndsWith('NONE', $response->getContent());
        $this->assertDatabaseMissing('terminal_commands', ['kind' => 'close']);
        $response = $this->getJson('/api/v1/terminals')->assertOk();
        $this->assertFalse(collect($response->json('links'))->firstWhere('id', $master['link']['id'])['continuity_ok']);
        $this->travel(16)->seconds();
        $this->snapshot($follower, [$position])->assertOk();
        $this->assertDatabaseMissing('terminal_commands', ['kind' => 'close']);
    }

    public function test_stale_source_and_exposure_limits_reject_new_copies(): void
    {
        [$master, $follower] = $this->scenario();
        $this->snapshot($master, [$this->position(['opened_at' => now()->subMinute()->getTimestampMs()])])->assertOk();
        $this->snapshot($follower)->assertOk();
        $this->assertDatabaseHas('terminal_copies', ['status' => 'ignored']);
        $this->assertDatabaseMissing('terminal_commands', ['status' => 'dispatched']);
    }

    public function test_superseded_amend_receipt_is_acked_and_does_not_block_a_full_close(): void
    {
        [$master, $follower] = $this->scenario();
        $open = $this->deliverOpen($master, $follower);
        $position = $this->followerPosition($open);
        $this->snapshot($follower, [$position], [$this->receipt($open)])->assertOk();
        $this->snapshot($master, [$this->position(['stop_loss' => '1.05'])])->assertOk();
        $response = $this->snapshot($follower, [$position])->assertOk();
        $amend = explode('|', explode("\n", $response->getContent())[1]);
        $this->assertSame('amend', $amend[2]);
        $this->snapshot($master)->assertOk();

        $response = $this->snapshot($follower, [$position], [$this->receipt($amend)])->assertOk();

        $this->assertStringContainsString('|'.$amend[1]."\nCOMMAND|", $response->getContent());
        $this->assertDatabaseHas('terminal_commands', ['command_id' => $amend[1], 'status' => 'superseded']);
    }

    public function test_uncertain_amend_does_not_block_partial_volume_reduction(): void
    {
        [$master, $follower] = $this->scenario();
        $open = $this->deliverOpen($master, $follower);
        $position = $this->followerPosition($open);
        $this->snapshot($follower, [$position], [$this->receipt($open)])->assertOk();
        $this->snapshot($master, [$this->position(['stop_loss' => '1.05'])])->assertOk();
        $response = $this->snapshot($follower, [$position])->assertOk();
        $amend = explode('|', explode("\n", $response->getContent())[1]);
        $this->snapshot($master, [$this->position(['stop_loss' => '1.05', 'volume_micros' => 50000])])->assertOk();

        $response = $this->snapshot($follower, [$position], [$this->receipt($amend, 'unknown')])->assertOk();

        $close = explode('|', explode("\n", $response->getContent())[1]);
        $this->assertSame('close', $close[2]);
        $this->assertSame('30000', $close[5]);
        $this->assertDatabaseHas('terminal_commands', ['command_id' => $amend[1], 'status' => 'superseded']);
    }
}
