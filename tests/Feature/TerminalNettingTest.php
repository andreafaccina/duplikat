<?php

namespace Tests\Feature;

use App\Models\CopyRule;
use App\Models\TerminalLink;
use App\Models\TerminalNettingAllocation;
use App\Models\TerminalNettingCommand;
use App\Models\TerminalNettingLedger;
use App\Models\TerminalSnapshot;
use App\Models\User;
use App\Trading\Terminal\NettingCoordinator;
use App\Trading\Terminal\NettingDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TerminalNettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_flag_prevents_acquiring_or_dispatching_any_netted_symbol(): void
    {
        [$owner,$master,$follower,$rule] = $this->scenario();
        $this->assertFalse(config('terminal.netting_enabled'));
        $this->assertNull($this->cycle($owner, $follower));
        $this->assertDatabaseCount('terminal_netting_ledgers', 0);
        $this->assertDatabaseCount('terminal_netting_commands', 0);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public function test_verified_open_increment_partial_reduction_and_close_use_one_owned_position_and_per_slice_quota(): void
    {
        [$owner,$master,$follower,$rule] = $this->scenario();
        config(['terminal.netting_enabled' => true]);
        $line = $this->cycle($owner, $follower);
        $this->assertStringStartsWith('NETCOMMAND|', $line);
        $this->assertCount(16, explode('|', $line));
        $first = TerminalNettingCommand::sole();
        $this->assertDatabaseHas('billing_usages', ['status' => 'reserved']);
        $this->assertNull($this->cycle($owner, $follower));
        $this->fill($follower, $first, '501', 100000);
        $this->assertNull($this->cycle($owner, $follower));
        $this->assertSame('filled', $first->fresh()->status);
        $this->assertSame(100000, TerminalNettingAllocation::sole()->volume_micros);
        $this->assertDatabaseHas('billing_usages', ['status' => 'consumed']);
        $sources = $master->snapshot->positions;
        $sources[] = $this->source('slice-2');
        $master->snapshot->update(['positions' => $sources]);
        $this->assertStringStartsWith('NETCOMMAND|', $this->cycle($owner, $follower));
        $second = TerminalNettingCommand::latest('id')->first();
        $this->assertSame('open', $second->kind);
        $this->fill($follower, $second, '502', 200000);
        $this->cycle($owner, $follower);
        $this->assertDatabaseCount('terminal_netting_allocations', 2);
        $this->assertDatabaseHas('billing_usage_periods', ['consumed_count' => 2, 'reserved_count' => 0]);
        $sources[1]['volume_micros'] = 50000;
        $master->snapshot->update(['positions' => $sources]);
        $this->assertStringContainsString('|close|', $this->cycle($owner, $follower));
        $close = TerminalNettingCommand::latest('id')->first();
        $this->assertSame(50000, $close->requested_volume_micros);
        $this->fill($follower, $close, '503', 150000);
        $this->cycle($owner, $follower);
        $master->snapshot->update(['positions' => []]);
        config(['terminal.netting_enabled' => false]);
        $owner->update(['copy_paused' => true, 'admin_copy_paused' => true]);
        $rule->update(['enabled' => false]);
        $this->assertStringContainsString('|close|', $this->cycle($owner, $follower));
        $close = TerminalNettingCommand::latest('id')->first();
        $this->fill($follower, $close, '504', 50000);
        $this->assertStringContainsString('|close|', $this->cycle($owner, $follower));
        $close = TerminalNettingCommand::latest('id')->first();
        $this->fill($follower, $close, '505', 0);
        $this->assertNull($this->cycle($owner, $follower));
        $this->assertSame(0, TerminalNettingLedger::sole()->state['volume_micros']);
        $this->assertDatabaseHas('billing_usage_periods', ['consumed_count' => 2, 'reserved_count' => 0]);
    }

    public function test_manual_position_pending_order_and_missing_history_each_prevent_initial_acquisition(): void
    {
        [$owner,$master,$follower] = $this->scenario();
        config(['terminal.netting_enabled' => true]);
        $follower->snapshot->update(['positions' => [$this->position(100000)]]);
        $this->assertNull($this->cycle($owner, $follower));
        $follower->snapshot->update(['positions' => [], 'netting_proof' => [...$this->proof(), 'pending_symbols' => ['EURUSD']]]);
        $this->assertNull($this->cycle($owner, $follower));
        $follower->snapshot->update(['netting_proof' => null]);
        $this->assertNull($this->cycle($owner, $follower));
        $this->assertDatabaseCount('terminal_netting_ledgers', 0);
    }

    public function test_unknown_execution_never_redispatches_and_receipt_alone_never_confirms_or_releases(): void
    {
        [$owner,$master,$follower] = $this->scenario();
        config(['terminal.netting_enabled' => true]);
        $this->cycle($owner, $follower);
        $command = TerminalNettingCommand::sole();
        DB::transaction(fn () => app(NettingCoordinator::class)->receipt($follower, ['command_id' => $command->command_id, 'status' => 'filled', 'ticket' => '77', 'volume_micros' => 100000, 'error_code' => null]));
        $this->assertSame('unknown', $command->fresh()->status);
        $this->assertNull($this->cycle($owner, $follower));
        $this->assertDatabaseCount('terminal_netting_commands', 1);
        $this->assertDatabaseCount('terminal_netting_allocations', 0);
        $this->assertDatabaseHas('billing_usages', ['status' => 'reserved']);
    }

    public function test_foreign_deal_even_with_unchanged_net_volume_quarantines_and_never_touches_manual_trading(): void
    {
        [$owner,$master,$follower] = $this->scenario();
        config(['terminal.netting_enabled' => true]);
        $this->cycle($owner, $follower);
        $command = TerminalNettingCommand::sole();
        $this->fill($follower, $command, '501', 100000);
        $this->cycle($owner, $follower);
        $proof = $follower->snapshot->fresh()->netting_proof;
        $proof['deals'][] = [...$proof['deals'][0], 'id' => '999', 'magic' => 0, 'comment' => 'manual', 'entry' => 'out', 'side' => 'sell', 'volume_micros' => 10000];
        $follower->snapshot->update(['netting_proof' => $proof]);
        $this->assertNull($this->cycle($owner, $follower));
        $this->assertSame('quarantined', TerminalNettingLedger::sole()->status);
        $this->assertSame('netting_foreign_deal', TerminalNettingLedger::sole()->state['reason']);
        $this->assertDatabaseCount('terminal_netting_commands', 1);
    }

    public function test_direction_and_protection_conflicts_refuse_new_allocations_but_allow_owned_closes(): void
    {
        [$owner,$master,$follower] = $this->scenario();
        config(['terminal.netting_enabled' => true]);
        $this->cycle($owner, $follower);
        $this->fill($follower, TerminalNettingCommand::sole(), '501', 100000);
        $this->cycle($owner, $follower);
        $sources = [$this->source(), [...$this->source('opposite'), 'side' => 'sell'], [...$this->source('other-sl'), 'stop_loss' => '1.04']];
        $master->snapshot->update(['positions' => $sources]);
        $this->assertNull($this->cycle($owner, $follower));
        $this->assertDatabaseCount('terminal_netting_commands', 1);
        $this->assertDatabaseHas('terminal_copies', ['source_position_ref' => 'opposite', 'status' => 'ignored']);
        $this->assertDatabaseHas('terminal_copies', ['source_position_ref' => 'other-sl', 'status' => 'ignored']);
        $master->snapshot->update(['positions' => array_slice($sources, 1)]);
        $this->assertStringContainsString('|close|', $this->cycle($owner, $follower));
        $this->assertSame('active', TerminalNettingLedger::sole()->status);
    }

    public function test_dispatch_rechecks_current_policy_and_does_not_reserve_quota_for_cancelled_opening(): void
    {
        [$owner,$master,$follower,$rule] = $this->scenario();
        config(['terminal.netting_enabled' => true]);
        DB::transaction(fn () => app(NettingCoordinator::class)->reconcile($owner->id));
        $rule->update(['enabled' => false]);
        $this->assertNull(DB::transaction(fn () => app(NettingDelivery::class)->claim($follower)));
        $this->assertSame('cancelled', TerminalNettingCommand::sole()->status);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public function test_known_refusal_releases_quota_only_after_current_history_proves_no_fill(): void
    {
        [$owner,$master,$follower] = $this->scenario();
        config(['terminal.netting_enabled' => true]);
        $this->cycle($owner, $follower);
        $command = TerminalNettingCommand::sole();
        $this->assertTrue(DB::transaction(fn () => app(NettingCoordinator::class)->receipt($follower,
            ['command_id' => $command->command_id, 'status' => 'rejected', 'ticket' => null, 'volume_micros' => null, 'error_code' => 'LOCAL_GUARD'])));
        $this->assertSame('rejected', $command->fresh()->status);
        $this->assertDatabaseHas('billing_usages', ['status' => 'released']);
        $this->assertNull($this->cycle($owner, $follower));
        $this->assertDatabaseCount('terminal_netting_commands', 1);
    }

    public function test_rejected_receipt_cannot_override_an_authoritative_fill_or_refund_its_quota(): void
    {
        [$owner,$master,$follower] = $this->scenario();
        config(['terminal.netting_enabled' => true]);
        $this->cycle($owner, $follower);
        $command = TerminalNettingCommand::sole();
        $this->fill($follower, $command, '501', 100000);
        DB::transaction(fn () => app(NettingCoordinator::class)->receipt($follower,
            ['command_id' => $command->command_id, 'status' => 'rejected', 'ticket' => null, 'volume_micros' => null, 'error_code' => 'INCONSISTENT']));
        $this->assertSame('filled', $command->fresh()->status);
        $this->assertDatabaseHas('billing_usages', ['status' => 'consumed']);
        $this->assertSame(100000, TerminalNettingAllocation::sole()->volume_micros);
    }

    public function test_partial_fill_and_duplicate_history_preserve_unknown_and_never_repeat_the_order(): void
    {
        [$owner,$master,$follower] = $this->scenario();
        config(['terminal.netting_enabled' => true]);
        $this->cycle($owner, $follower);
        $command = TerminalNettingCommand::sole();
        $this->fill($follower, $command, '501', 50000);
        $proof = $follower->snapshot->fresh()->netting_proof;
        $proof['deals'][0]['volume_micros'] = 50000;
        $follower->snapshot->update(['netting_proof' => $proof]);
        $this->assertNull($this->cycle($owner, $follower));
        $this->assertNull($this->cycle($owner, $follower));
        $this->assertSame('unknown', $command->fresh()->status);
        $this->assertSame(50000, $command->fresh()->confirmed_volume_micros);
        $this->assertSame(50000, TerminalNettingAllocation::sole()->volume_micros);
        $this->assertDatabaseCount('terminal_netting_commands', 1);
        $this->assertDatabaseHas('billing_usage_periods', ['consumed_count' => 1, 'reserved_count' => 0]);
    }

    public function test_history_gap_quarantines_ownership_and_missing_recent_deals_never_allow_a_new_command(): void
    {
        [$owner,$master,$follower] = $this->scenario();
        config(['terminal.netting_enabled' => true]);
        $this->cycle($owner, $follower);
        $this->fill($follower, TerminalNettingCommand::sole(), '501', 100000);
        $this->cycle($owner, $follower);
        $proof = $follower->snapshot->fresh()->netting_proof;
        $follower->snapshot->update(['netting_proof' => [...$proof, 'deals' => []]]);
        $this->assertNull($this->cycle($owner, $follower));
        $this->assertSame('active', TerminalNettingLedger::sole()->status);
        $this->assertSame(100000, TerminalNettingAllocation::sole()->volume_micros);
        $proof['from_ms'] = $proof['to_ms'] + 1;
        $proof['to_ms'] += 2;
        $follower->snapshot->update(['netting_proof' => $proof]);
        $this->assertNull($this->cycle($owner, $follower));
        $this->assertSame('netting_history_gap', TerminalNettingLedger::sole()->state['reason']);
    }

    public function test_economic_snapshot_and_gross_exposure_limits_apply_to_netting_before_any_quota_reservation(): void
    {
        [$owner,$master,$follower,$rule] = $this->scenario();
        config(['terminal.netting_enabled' => true]);
        $rule->update(['risk_policy' => ['mode' => 'risk_percent', 'risk_bps' => 100]]);
        $this->assertNull($this->cycle($owner, $follower));
        $this->assertDatabaseCount('terminal_netting_commands', 0);
        $this->assertDatabaseCount('billing_usages', 0);
        $this->assertDatabaseHas('audit_entries', ['action' => 'terminal.netting_open_ignored']);
    }

    public function test_queued_close_is_cancelled_when_the_current_master_no_longer_requires_reduction(): void
    {
        [$owner,$master,$follower] = $this->scenario();
        config(['terminal.netting_enabled' => true]);
        $this->cycle($owner, $follower);
        $this->fill($follower, TerminalNettingCommand::sole(), '501', 100000);
        $this->cycle($owner, $follower);
        $master->snapshot->update(['positions' => []]);
        DB::transaction(fn () => app(NettingCoordinator::class)->reconcile($owner->id));
        $close = TerminalNettingCommand::latest('id')->first();
        $master->snapshot->update(['positions' => [$this->source()]]);
        $this->assertNull(DB::transaction(fn () => app(NettingDelivery::class)->claim($follower)));
        $this->assertSame('cancelled', $close->fresh()->status);
        $this->assertSame('netting_reduction_changed', $close->fresh()->error_code);
        $this->assertSame(100000, TerminalNettingAllocation::sole()->volume_micros);
    }

    public function test_queued_close_waits_for_a_fresh_continuous_master_snapshot_before_dispatch(): void
    {
        [$owner,$master,$follower] = $this->scenario();
        config(['terminal.netting_enabled' => true]);
        $this->cycle($owner, $follower);
        $this->fill($follower, TerminalNettingCommand::sole(), '501', 100000);
        $this->cycle($owner, $follower);
        $master->snapshot->update(['positions' => []]);
        DB::transaction(fn () => app(NettingCoordinator::class)->reconcile($owner->id));
        $close = TerminalNettingCommand::latest('id')->first();
        $master->snapshot->update(['continuity_ok' => false]);
        $this->assertNull(DB::transaction(fn () => app(NettingDelivery::class)->claim($follower)));
        $this->assertSame('queued', $close->fresh()->status);
        $master->snapshot->update(['continuity_ok' => true]);
        $this->assertStringContainsString('|close|', DB::transaction(fn () => app(NettingDelivery::class)->claim($follower)));
    }

    public function test_replayed_deal_identifier_with_changed_content_quarantines_before_derived_writes(): void
    {
        [$owner,$master,$follower] = $this->scenario();
        config(['terminal.netting_enabled' => true]);
        $this->cycle($owner, $follower);
        $command = TerminalNettingCommand::sole();
        $this->fill($follower, $command, '501', 100000);
        $this->cycle($owner, $follower);
        $proof = $follower->snapshot->fresh()->netting_proof;
        $proof['deals'][0]['comment'] = 'manual-rewritten';
        $proof['deals'][0]['volume_micros'] = 50000;
        $follower->snapshot->update(['netting_proof' => $proof]);
        $this->assertNull($this->cycle($owner, $follower));
        $this->assertSame('netting_deal_content_changed', TerminalNettingLedger::sole()->state['reason']);
        $this->assertSame(100000, TerminalNettingLedger::sole()->state['volume_micros']);
        $this->assertSame(100000, TerminalNettingAllocation::sole()->volume_micros);
        $this->assertSame(100000, $command->fresh()->confirmed_volume_micros);
    }

    public function test_overfill_rolls_back_allocations_confirmations_and_billing_before_quarantining(): void
    {
        [$owner,$master,$follower] = $this->scenario();
        config(['terminal.netting_enabled' => true]);
        $this->cycle($owner, $follower);
        $command = TerminalNettingCommand::sole();
        $this->fill($follower, $command, '501', 200000);
        $proof = $follower->snapshot->fresh()->netting_proof;
        $proof['deals'][0]['volume_micros'] = 200000;
        $follower->snapshot->update(['netting_proof' => $proof]);
        $this->assertNull($this->cycle($owner, $follower));
        $this->assertSame('netting_overfill', TerminalNettingLedger::sole()->state['reason']);
        $this->assertSame(0, TerminalNettingLedger::sole()->state['volume_micros']);
        $this->assertSame(0, $command->fresh()->confirmed_volume_micros);
        $this->assertDatabaseCount('terminal_netting_allocations', 0);
        $this->assertDatabaseHas('billing_usages', ['status' => 'reserved']);
        $this->assertDatabaseHas('billing_usage_periods', ['reserved_count' => 1, 'consumed_count' => 0]);
    }

    public function test_final_position_mismatch_rolls_back_the_whole_derived_fill_before_quarantining(): void
    {
        [$owner,$master,$follower] = $this->scenario();
        config(['terminal.netting_enabled' => true]);
        $this->cycle($owner, $follower);
        $command = TerminalNettingCommand::sole();
        $this->fill($follower, $command, '501', 90000);
        $this->assertNull($this->cycle($owner, $follower));
        $this->assertSame('netting_position_mismatch', TerminalNettingLedger::sole()->state['reason']);
        $this->assertSame(0, TerminalNettingLedger::sole()->state['volume_micros']);
        $this->assertSame(0, $command->fresh()->confirmed_volume_micros);
        $this->assertDatabaseCount('terminal_netting_allocations', 0);
        $this->assertDatabaseHas('billing_usages', ['status' => 'reserved']);
        $this->assertDatabaseHas('billing_usage_periods', ['reserved_count' => 1, 'consumed_count' => 0]);
    }

    public function test_http_exchange_accepts_bounded_native_proof_and_dispatches_only_the_dedicated_protocol(): void
    {
        [$owner,$master,$follower] = $this->scenario();
        config(['terminal.netting_enabled' => true]);
        $token = 'dt_'.str_repeat('a', 64);
        $follower->update(['token_hash' => hash('sha256', $token)]);
        $body = ['session_id' => 'netting-native-session-1', 'sequence' => 1, 'observed_at' => now()->getTimestampMs(),
            'account' => ['platform' => 'mt5', 'login' => $follower->login, 'server' => $follower->server, 'demo' => true, 'hedged' => false,
                'connected' => true, 'trade_allowed' => true, 'currency' => 'EUR'],
            'symbols' => $follower->snapshot->symbols, 'positions' => [], 'receipts' => [], 'continuity_ok' => true, 'netting_proof' => $this->proof()];
        $response = $this->withToken($token)->postJson('/api/terminal/v1/exchange', $body)->assertOk();
        $this->assertStringContainsString("\nNETCOMMAND|", $response->getContent());
        $this->assertSame(1, $follower->fresh()->snapshot->netting_proof['version']);
        $this->assertArrayNotHasKey('netting_proof', $follower->fresh()->snapshot->toArray());
        $this->assertDatabaseCount('terminal_commands', 0);
        $this->assertDatabaseCount('terminal_netting_commands', 1);
    }

    public function test_rule_api_requires_server_feature_and_native_opt_in_before_enabling_a_netted_follower(): void
    {
        [$owner,$master,$follower,$rule] = $this->scenario();
        $rule->delete();
        $body = ['master_account_id' => $master->trading_account_id, 'follower_account_id' => $follower->trading_account_id,
            'symbols' => ['EURUSD'], 'multiplier_bps' => 10000];
        $this->actingAs($owner)->postJson('/api/v1/rules', $body)->assertUnprocessable()->assertJsonValidationErrors('configuration');
        config(['terminal.netting_enabled' => true]);
        $savedProof = $follower->snapshot->netting_proof;
        $follower->snapshot->update(['netting_proof' => null]);
        $this->postJson('/api/v1/rules', $body)->assertUnprocessable()->assertJsonValidationErrors('configuration');
        $follower->snapshot->update(['netting_proof' => [...$savedProof, 'complete' => false]]);
        $this->postJson('/api/v1/rules', $body)->assertUnprocessable()->assertJsonValidationErrors('configuration');
        $this->assertDatabaseCount('copy_rules', 0);
        $follower->snapshot->update(['netting_proof' => $savedProof]);
        $this->postJson('/api/v1/rules', $body)->assertCreated();
        $this->getJson('/api/v1/overview')->assertOk()->assertJsonPath('features.terminal_netting', true);
        $token = 'dt_'.str_repeat('b', 64);
        $follower->update(['token_hash' => hash('sha256', $token)]);
        $payload = ['session_id' => 'netting-api-session-1', 'sequence' => 1, 'observed_at' => now()->getTimestampMs(),
            'account' => ['platform' => 'mt5', 'login' => $follower->login, 'server' => $follower->server, 'demo' => true, 'hedged' => false,
                'connected' => true, 'trade_allowed' => true, 'currency' => 'EUR'],
            'symbols' => $follower->snapshot->symbols, 'positions' => [], 'receipts' => [], 'continuity_ok' => true, 'netting_proof' => $savedProof];
        $response = $this->withToken($token)->postJson('/api/terminal/v1/exchange', $payload)->assertOk();
        $this->assertStringContainsString("\nNETCOMMAND|", $response->getContent());
        $this->assertDatabaseCount('terminal_commands', 0);
    }

    public function test_netted_rule_api_and_receipts_remain_scoped_to_the_owner_and_terminal_link(): void
    {
        [$owner,$master,$follower,$rule] = $this->scenario();
        $rule->delete();
        config(['terminal.netting_enabled' => true]);
        $this->actingAs(User::factory()->create())->postJson('/api/v1/rules',
            ['master_account_id' => $master->trading_account_id, 'follower_account_id' => $follower->trading_account_id,
                'symbols' => ['EURUSD'], 'multiplier_bps' => 10000])->assertNotFound();
        $this->assertDatabaseCount('copy_rules', 0);
        $newRule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->trading_account_id, 'follower_account_id' => $follower->trading_account_id,
            'symbols' => ['EURUSD'], 'multiplier_bps' => 10000, 'created_at' => now()->subSeconds(2)]);
        $this->cycle($owner, $follower);
        $command = TerminalNettingCommand::sole();
        $this->assertFalse(DB::transaction(fn () => app(NettingCoordinator::class)->receipt($master,
            ['command_id' => $command->command_id, 'status' => 'rejected', 'ticket' => null, 'volume_micros' => null, 'error_code' => 'OTHER_LINK'])));
        $this->assertSame('dispatched', $command->fresh()->status);
        $this->assertDatabaseHas('billing_usages', ['status' => 'reserved']);
    }

    private function scenario(): array
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $master = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
        $follower = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
        $follower->account->update(['account_type' => 'NETTED']);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $master->id, 'positions' => [$this->source()]]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $follower->id, 'account_state' => ['platform' => 'mt5', 'demo' => true, 'hedged' => false, 'connected' => true, 'trade_allowed' => true],
            'netting_proof' => $this->proof()]);
        $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->trading_account_id, 'follower_account_id' => $follower->trading_account_id,
            'symbols' => ['EURUSD'], 'multiplier_bps' => 10000, 'created_at' => now()->subSeconds(2)]);

        return [$owner, $master->load('snapshot'), $follower->load('snapshot'), $rule];
    }

    private function cycle(User $owner, TerminalLink $follower): ?string
    {
        return DB::transaction(function () use ($owner, $follower): ?string {
            User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
            app(NettingCoordinator::class)->reconcile($owner->id);

            return app(NettingDelivery::class)->claim($follower);
        });
    }

    private function source(string $ref = 'source-1'): array
    {
        return ['position_ref' => $ref, 'ticket' => '123', 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000, 'opened_at' => now()->getTimestampMs(),
            'stop_loss' => '1.05', 'take_profit' => '1.15', 'magic' => 0, 'comment' => ''];
    }

    private function proof(): array
    {
        return ['version' => 1, 'complete' => true, 'from_ms' => now()->subDay()->getTimestampMs(), 'to_ms' => now()->getTimestampMs(), 'pending_symbols' => [], 'deals' => []];
    }

    private function position(int $volume): array
    {
        return [...$this->source('77'), 'ticket' => '88', 'volume_micros' => $volume];
    }

    private function fill(TerminalLink $follower, TerminalNettingCommand $command, string $id, int $total): void
    {
        $ledger = $command->ledger;
        $proof = $follower->snapshot->fresh()->netting_proof;
        $proof['deals'][] = ['id' => $id, 'position_ref' => '77', 'symbol' => 'EURUSD', 'side' => $command->kind === 'open' ? 'buy' : 'sell', 'entry' => $command->kind === 'open' ? 'in' : 'out',
            'volume_micros' => $command->requested_volume_micros, 'magic' => $ledger->magic, 'comment' => 'DN:'.substr($command->command_id, 0, 24), 'reason' => 'expert', 'time_ms' => now()->getTimestampMs()];
        $follower->snapshot->update(['netting_proof' => $proof, 'positions' => $total > 0 ? [$this->position($total)] : []]);
    }
}
