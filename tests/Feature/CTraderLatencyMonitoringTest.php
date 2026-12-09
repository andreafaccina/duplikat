<?php

namespace Tests\Feature;

use App\Models\CTraderCommand;
use App\Models\CTraderPendingOrder;
use App\Models\TerminalCommand;
use App\Models\TerminalCopy;
use App\Models\TerminalNettingLedger;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CTraderLatencyMonitoringTest extends TestCase
{
    use RefreshDatabase;

    public function test_broker_waiting_for_a_pending_trigger_is_not_copy_latency_or_a_stale_market_command(): void
    {
        $this->freezeTime();
        $pending = CTraderPendingOrder::factory()->create();
        $command = CTraderCommand::findOrFail($pending->place_command_id);
        $command->update(['created_at' => now()->subHours(2)]);
        $owner = User::findOrFail($pending->user_id);
        $this->actingAs($owner)->getJson('/api/v1/monitoring')->assertOk()->assertJsonPath('summary.pending_stale', 0);
        $end = now()->getTimestampMs();
        $command->update(['status' => 'filled', 'queued_at_ms' => $end - 7200000, 'dispatched_at_ms' => $end - 7200000, 'confirmed_at_ms' => $end]);
        $this->getJson('/api/v1/monitoring')->assertOk()->assertJsonPath('ctrader_latency.samples', 0);
        $pending->update(['status' => 'needs_review']);
        $command->update(['status' => 'accepted']);
        $this->getJson('/api/v1/monitoring')->assertOk()->assertJsonPath('summary.uncertain_commands', 1);
    }

    public function test_quarantined_netting_ledgers_are_visible_even_with_new_netting_openings_disabled(): void
    {
        $ledger = TerminalNettingLedger::factory()->create(['status' => 'quarantined']);
        config(['terminal.netting_enabled' => false]);
        $response = $this->actingAs(User::findOrFail($ledger->user_id))->getJson('/api/v1/monitoring')->assertOk();
        $this->assertSame(1, collect($response->json('issues'))->firstWhere('code', 'terminal_netting_quarantined')['count']);
    }

    public function test_legacy_commands_do_not_invent_millisecond_samples_and_monitoring_does_not_change_them(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00.123Z'));
        Http::fake();
        $command = CTraderCommand::factory()->create(['status' => 'filled', 'sent_at' => now()->subSecond(), 'finished_at' => now()]);
        $owner = User::findOrFail($command->user_id);
        $owner->forceFill(['email_verified_at' => null])->save();
        $before = $command->fresh()->getRawOriginal();

        $response = $this->actingAs($owner)->getJson('/api/v1/monitoring')->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame([
            'source' => 'ctrader_commands', 'window_hours' => 24, 'sample_limit' => 500, 'samples' => 0,
            'queue_wait' => ['samples' => 0, 'p50_ms' => null, 'p95_ms' => null, 'max_ms' => null],
            'confirmation' => ['samples' => 0, 'p50_ms' => null, 'p95_ms' => null, 'max_ms' => null],
            'total' => ['samples' => 0, 'p50_ms' => null, 'p95_ms' => null, 'max_ms' => null],
        ], $response->json('ctrader_latency'));
        $this->assertSame('terminal_commands', $response->json('latency.source'));
        $this->assertSame($before, $command->fresh()->getRawOriginal());
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('audit_entries', 0);
        Http::assertNothingSent();
    }

    public function test_ctrader_percentiles_use_only_complete_valid_confirmations_and_remain_separate_from_terminals(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00.123Z'));
        $end = now()->getTimestampMs();
        $command = CTraderCommand::factory()->create(['status' => 'filled', 'queued_at_ms' => $end - 1000, 'dispatched_at_ms' => $end - 1000, 'confirmed_at_ms' => $end - 1000,
            'payload' => ['secret_marker' => 'private-broker-payload']]);
        $invalid = [
            ['queued_at_ms' => null], ['dispatched_at_ms' => null], ['confirmed_at_ms' => null],
            ['queued_at_ms' => $end, 'dispatched_at_ms' => $end - 1, 'confirmed_at_ms' => $end],
            ['queued_at_ms' => $end - 100, 'dispatched_at_ms' => $end - 1, 'confirmed_at_ms' => $end - 2],
            ['confirmed_at_ms' => $end + 1], ['queued_at_ms' => $end - 86400002, 'dispatched_at_ms' => $end - 86400002, 'confirmed_at_ms' => $end - 86400001],
        ];
        foreach (['prepared', 'submitting', 'submitted', 'accepted', 'partially_filled', 'unknown', 'rejected', 'retry_requested', 'superseded'] as $status) {
            $invalid[] = ['status' => $status];
        }
        $this->duplicate($command, [
            ['queued_at_ms' => $end - 1000, 'dispatched_at_ms' => $end - 990, 'confirmed_at_ms' => $end - 970],
            ['queued_at_ms' => $end - 1000, 'dispatched_at_ms' => $end - 980, 'confirmed_at_ms' => $end - 940],
            ['queued_at_ms' => $end - 1000, 'dispatched_at_ms' => $end - 900, 'confirmed_at_ms' => $end - 700],
            ...$invalid,
        ]);
        $terminalCopy = TerminalCopy::factory()->create(['user_id' => $command->user_id]);
        TerminalCommand::factory()->create(['terminal_copy_id' => $terminalCopy->id, 'status' => 'filled', 'queued_at_ms' => $end - 9000, 'dispatched_at_ms' => $end - 8000, 'confirmed_at_ms' => $end - 7000]);

        $response = $this->actingAs(User::findOrFail($command->user_id))->getJson('/api/v1/monitoring')->assertOk()
            ->assertJsonPath('ctrader_latency.samples', 4)->assertJsonPath('latency.samples', 1)->assertJsonPath('latency.total.max_ms', 2000);

        $this->assertSame(['samples' => 4, 'p50_ms' => 10, 'p95_ms' => 100, 'max_ms' => 100], $response->json('ctrader_latency.queue_wait'));
        $this->assertSame(['samples' => 4, 'p50_ms' => 20, 'p95_ms' => 200, 'max_ms' => 200], $response->json('ctrader_latency.confirmation'));
        $this->assertSame(['samples' => 4, 'p50_ms' => 30, 'p95_ms' => 300, 'max_ms' => 300], $response->json('ctrader_latency.total'));
        $this->assertStringNotContainsString('private-broker-payload', $response->getContent());
        $this->assertStringNotContainsString($command->command_id, $response->getContent());
    }

    public function test_confirmation_window_includes_both_boundaries_and_cannot_be_switched_to_another_tenant(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00.123Z'));
        $end = now()->getTimestampMs();
        $start = $end - 86400000;
        $command = CTraderCommand::factory()->create(['status' => 'filled', 'queued_at_ms' => $start, 'dispatched_at_ms' => $start, 'confirmed_at_ms' => $start]);
        $this->duplicate($command, [['queued_at_ms' => $end, 'dispatched_at_ms' => $end, 'confirmed_at_ms' => $end]]);
        $foreign = CTraderCommand::factory()->create(['status' => 'filled', 'queued_at_ms' => $end - 9000, 'dispatched_at_ms' => $end - 8000, 'confirmed_at_ms' => $end - 7000]);

        $this->actingAs(User::findOrFail($command->user_id))->getJson('/api/v1/monitoring?user_id='.$foreign->user_id)->assertOk()
            ->assertJsonPath('ctrader_latency.samples', 2)->assertJsonPath('ctrader_latency.queue_wait.max_ms', 0)
            ->assertJsonPath('ctrader_latency.confirmation.max_ms', 0)->assertJsonPath('ctrader_latency.total.max_ms', 0);
    }

    public function test_sampling_is_limited_to_the_latest_500_confirmations_with_id_as_a_stable_tiebreaker(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00.123Z'));
        $end = now()->subSecond()->getTimestampMs();
        $command = CTraderCommand::factory()->create(['status' => 'filled', 'queued_at_ms' => $end - 1000000, 'dispatched_at_ms' => $end, 'confirmed_at_ms' => $end]);
        $this->duplicate($command, array_fill(0, 500, ['queued_at_ms' => $end - 1]));
        $this->duplicate($command, [['queued_at_ms' => $end - 1000000, 'dispatched_at_ms' => $end - 1, 'confirmed_at_ms' => $end - 1], ['confirmed_at_ms' => now()->addSecond()->getTimestampMs()]]);

        $this->actingAs(User::findOrFail($command->user_id))->getJson('/api/v1/monitoring')->assertOk()
            ->assertJsonPath('ctrader_latency.samples', 500)->assertJsonPath('ctrader_latency.sample_limit', 500)
            ->assertJsonPath('ctrader_latency.queue_wait.max_ms', 1)->assertJsonPath('ctrader_latency.total.p95_ms', 1);
    }

    /** @param list<array<string, mixed>> $changes */
    private function duplicate(CTraderCommand $command, array $changes): void
    {
        $attributes = $command->getRawOriginal();
        unset($attributes['id']);
        $rows = [];
        foreach ($changes as $change) {
            $rows[] = [...$attributes, 'command_id' => (string) Str::uuid(), ...$change];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('ctrader_commands')->insert($chunk);
        }
    }
}
