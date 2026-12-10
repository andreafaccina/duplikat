<?php

namespace Tests\Feature;

use App\Models\BillingPlan;
use App\Models\BillingUsagePeriod;
use App\Models\CopyRule;
use App\Models\TerminalCommand;
use App\Models\TerminalLink;
use App\Models\User;
use App\Trading\Terminal\TerminalDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_billing_blocks_new_terminal_openings_but_allows_closes_without_refunding_usage(): void
    {
        [$master, $follower] = $this->scenario();
        BillingPlan::where('code', 'free')->update(['monthly_trade_limit' => 1]);
        $open = $this->deliverOpen($master, $follower);
        $position = $this->followerPosition($open);
        $this->snapshot($follower, [$position], [$this->receipt($open)])->assertOk();
        $second = $this->position(['position_ref' => 'second-source', 'ticket' => '7002']);
        $this->snapshot($master, [$this->position(), $second])->assertOk();

        $this->snapshot($follower, [$position])->assertOk()->assertSeeText('NONE');

        $this->assertDatabaseHas('terminal_commands', ['status' => 'cancelled', 'error_code' => 'billing_trade_limit']);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->snapshot($master)->assertOk();
        $reply = $this->snapshot($follower, [$position])->assertOk();
        $close = explode('|', explode("\n", $reply->getContent())[1]);
        $this->assertSame('close', $close[2]);
        $this->snapshot($follower, [], [$this->receipt($close)])->assertOk();
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
    }

    public function test_unknown_terminal_result_reserves_quota_and_a_known_refusal_releases_it(): void
    {
        [$master, $follower] = $this->scenario();
        BillingPlan::where('code', 'free')->update(['monthly_trade_limit' => 1]);
        $open = $this->deliverOpen($master, $follower);
        $this->snapshot($follower, [], [$this->receipt($open, 'unknown')])->assertOk();
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
        $this->assertSame(0, BillingUsagePeriod::sole()->consumed_count);
        $this->snapshot($master, [$this->position(), $this->position(['position_ref' => 'second-source', 'ticket' => '7002'])])->assertOk();

        $reply = $this->snapshot($follower, [], [$this->receipt($open, 'rejected')])->assertOk();

        $next = explode('|', explode("\n", $reply->getContent())[1]);
        $this->assertSame('open', $next[2]);
        $this->assertNotSame($open[1], $next[1]);
        $this->assertSame(1, BillingUsagePeriod::sole()->reserved_count);
        $this->snapshot($follower, [$this->followerPosition($next)], [$this->receipt($next)])->assertOk();
        $this->assertSame(0, BillingUsagePeriod::sole()->reserved_count);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_stream_claim_delivers_without_a_new_follower_snapshot_and_records_server_times(): void
    {
        [$master, $follower] = $this->scenario();
        $session = ['session_id' => 'session_terminal_'.$follower['link']['id']];
        $metadata = $this->withToken($follower['token'])->postJson('/api/terminal/v1/session', $session)->assertOk();
        $source = $this->snapshot($master, [$this->position()])->assertOk();
        $this->assertSame($source->headers->get('X-Duplikat-Scope'), $metadata->headers->get('X-Duplikat-Scope'));
        $this->assertSame((string) $follower['link']['id'], $source->headers->get('X-Duplikat-Pending'));
        $queued = TerminalCommand::where('status', 'queued')->sole();
        $this->travel(125)->milliseconds();

        $delivered = $this->withToken($follower['token'])->postJson('/api/terminal/v1/claim', $session)->assertOk();

        $fields = explode('|', $delivered->getContent());
        $this->assertSame('COMMAND', $fields[0]);
        $this->assertSame($queued->command_id, $fields[1]);
        $this->assertSame(125, $queued->fresh()->dispatched_at_ms - $queued->queued_at_ms);
        $this->withToken($follower['token'])->postJson('/api/terminal/v1/claim', $session)->assertNoContent();
        $this->travel(175)->milliseconds();
        $this->snapshot($follower, [$this->followerPosition($fields)], [$this->receipt($fields)])->assertOk();
        $command = $queued->fresh();
        $this->assertSame('filled', $command->status);
        $this->assertSame(175, $command->confirmed_at_ms - $command->dispatched_at_ms);
        $this->assertSame($command->confirmed_at_ms, $command->receipt_at_ms);
        $this->getJson('/api/v1/terminals')->assertOk()->assertJsonPath('commands.0.queue_wait_ms', 125)->assertJsonPath('commands.0.confirmation_ms', 175);
    }

    public function test_burst_waits_for_previous_result_and_preserves_queued_command_identity(): void
    {
        [$master, $follower] = $this->scenario();
        $first = $this->position();
        $second = $this->position(['position_ref' => 'source-2', 'ticket' => '7002']);
        $this->snapshot($master, [$first, $second])->assertOk();
        $queued = TerminalCommand::where('status', 'queued')->orderBy('id')->get();
        $this->assertCount(2, $queued);
        $this->snapshot($master, [$first, $second])->assertOk();
        $this->assertSame($queued->pluck('command_id')->all(), TerminalCommand::where('status', 'queued')->orderBy('id')->pluck('command_id')->all());
        $open = explode('|', explode("\n", $this->snapshot($follower)->assertOk()->getContent())[1]);
        $third = $this->position(['position_ref' => 'source-3', 'ticket' => '7003']);
        $this->snapshot($master, [$first, $second, $third])->assertOk();
        $this->assertSame(2, TerminalCommand::where('status', 'queued')->count());
        $this->assertDatabaseMissing('terminal_copies', ['status' => 'ignored']);
        $this->snapshot($follower)->assertOk()->assertSeeText('NONE');

        $reply = $this->snapshot($follower, [$this->followerPosition($open)], [$this->receipt($open)])->assertOk();

        $next = explode('|', explode("\n", $reply->getContent())[1]);
        $this->assertSame($queued[1]->command_id, $next[1]);
        $this->assertSame('open', $next[2]);
        $this->assertSame(1, TerminalCommand::where('status', 'queued')->count());
    }

    public function test_dispatched_volume_is_reserved_and_unknown_result_does_not_permanently_ignore_next_source(): void
    {
        [$master, $follower] = $this->scenario();
        TerminalLink::findOrFail($follower['link']['id'])->account->update(['max_exposure_micros' => 100000]);
        $open = $this->deliverOpen($master, $follower);
        $second = $this->position(['position_ref' => 'source-2', 'ticket' => '7002']);
        $third = $this->position(['position_ref' => 'source-3', 'ticket' => '7003']);
        $this->snapshot($master, [$this->position(), $second, $third])->assertOk();
        $this->assertSame(1, TerminalCommand::where('status', 'queued')->count());
        $this->assertDatabaseHas('terminal_copies', ['source_position_ref' => 'source-3', 'status' => 'ignored']);
        $this->snapshot($follower, [], [$this->receipt($open, 'unknown')])->assertOk();
        $this->assertDatabaseHas('terminal_copies', ['source_position_ref' => 'source-2', 'status' => 'observing']);
        $this->assertSame(0, TerminalCommand::where('status', 'queued')->count());

        $reply = $this->snapshot($follower, [$this->followerPosition($open)])->assertOk();

        $this->assertStringContainsString('COMMAND|', $reply->getContent());
        $this->assertDatabaseHas('terminal_copies', ['source_position_ref' => 'source-2', 'status' => 'observing']);
    }

    public function test_stream_claim_replans_queued_commands_after_global_pause(): void
    {
        [$master, $follower] = $this->scenario();
        $this->snapshot($master, [$this->position()])->assertOk();
        $queued = TerminalCommand::where('status', 'queued')->sole();
        $this->putJson('/api/v1/copy-pause', ['paused' => true])->assertOk();

        $this->withToken($follower['token'])->postJson('/api/terminal/v1/claim', ['session_id' => 'session_terminal_'.$follower['link']['id']])->assertNoContent();

        $this->assertSame('cancelled', $queued->fresh()->status);
        $this->assertNull($queued->fresh()->submitted_at);
    }

    public function test_queued_open_is_cancelled_when_master_position_disappears_before_delivery(): void
    {
        [$master, $follower] = $this->scenario();
        $this->snapshot($master, [$this->position()])->assertOk();
        $queued = TerminalCommand::where('status', 'queued')->sole();

        $this->snapshot($master)->assertOk();

        $this->withToken($follower['token'])->postJson('/api/terminal/v1/claim', ['session_id' => 'session_terminal_'.$follower['link']['id']])->assertNoContent();
        $this->assertSame('cancelled', $queued->fresh()->status);
        $this->assertNull($queued->fresh()->submitted_at);
    }

    #[DataProvider('changedQueuedSources')]
    public function test_claim_rechecks_current_source_even_without_a_coordinator_pass(string $state): void
    {
        [$master, $follower] = $this->scenario();
        $this->snapshot($master, [$this->position()])->assertOk();
        $queued = TerminalCommand::where('terminal_link_id', $follower['link']['id'])->where('status', 'queued')->sole();
        $source = TerminalLink::findOrFail($master['link']['id'])->snapshot;
        $current = $state === 'closed' ? [] : [$this->position(['volume_micros' => 50000])];
        $source->update(['positions' => $current, 'source_positions' => $current]);

        $line = DB::transaction(function () use ($follower): ?string {
            $link = TerminalLink::findOrFail($follower['link']['id']);
            User::whereKey($link->user_id)->lockForUpdate()->firstOrFail();
            $link = TerminalLink::whereKey($link->id)->lockForUpdate()->firstOrFail();

            return app(TerminalDelivery::class)->claim($link);
        });
        $this->assertNull($line);

        $this->assertSame('cancelled', $queued->fresh()->status);
        $this->assertSame('source_position_'.$state, $queued->fresh()->error_code);
        $this->assertNull($queued->fresh()->submitted_at);
        $this->assertSame('ignored', $queued->fresh()->copy->status);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public static function changedQueuedSources(): array
    {
        return [['closed'], ['changed']];
    }

    public function test_lost_stream_delivery_expires_as_unknown_and_is_not_claimed_again(): void
    {
        [$master, $follower] = $this->scenario();
        $open = $this->deliverOpen($master, $follower);
        $command = TerminalCommand::where('command_id', $open[1])->sole();
        $this->travel(11)->seconds();

        $this->withToken($follower['token'])->postJson('/api/terminal/v1/claim', ['session_id' => 'session_terminal_'.$follower['link']['id']])->assertNoContent();

        $this->assertSame('unknown', $command->fresh()->status);
        $this->assertSame('receipt_missing', $command->fresh()->error_code);
        $this->assertSame($command->dispatched_at_ms, $command->fresh()->dispatched_at_ms);
        $this->assertSame(1, TerminalCommand::count());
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
