<?php

namespace Tests\Feature;

use App\Models\CopyExecution;
use App\Models\CTraderCommand;
use App\Models\CTraderConnection;
use App\Models\TerminalCommand;
use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Models\TradeEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class MonitoringTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_and_a_revoked_browser_session_cannot_read_monitoring(): void
    {
        $this->getJson('/api/v1/monitoring')->assertUnauthorized();
        $owner = User::factory()->create();
        $this->actingAs($owner)->withSession(['auth.version' => 0])->getJson('/api/v1/monitoring')->assertOk();
        $owner->forceFill(['auth_version' => 1])->save();
        $this->actingAs($owner->fresh())->getJson('/api/v1/monitoring')->assertUnauthorized();
    }

    public function test_an_empty_workspace_is_idle_and_cannot_select_another_tenant(): void
    {
        Http::preventStrayRequests();
        $owner = User::factory()->unverified()->create();
        $foreign = TerminalLink::factory()->online()->create();
        CTraderConnection::factory()->create();

        $response = $this->actingAs($owner)->getJson('/api/v1/monitoring?user_id='.$foreign->user_id)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $response->assertJsonPath('summary.status', 'idle')->assertJsonPath('summary.connections_total', 0)
            ->assertJsonPath('summary.issues_total', 0)->assertJsonPath('connections', [])->assertJsonPath('issues', [])
            ->assertJsonPath('latency.samples', 0)->assertJsonPath('latency.queue_wait.p50_ms', null)
            ->assertJsonPath('latency.confirmation.p95_ms', null)->assertJsonPath('latency.total.max_ms', null);
    }

    public function test_online_connections_expose_only_public_monitoring_fields_and_do_not_mutate_them(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        Http::preventStrayRequests();
        $owner = User::factory()->create();
        $link = TerminalLink::factory()->online()->create(['user_id' => $owner->id, 'session_id' => 'private-session', 'last_response' => 'private-response']);
        $link->account->update(['name' => '<img src=x onerror=alert(1)>']);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $link->id, 'positions' => [['secret_position' => 'private-position']], 'account_state' => ['trade_allowed' => true, 'login' => 'private-login']]);
        $connection = CTraderConnection::factory()->create(['user_id' => $owner->id, 'access_token' => 'private-access', 'refresh_token' => 'private-refresh',
            'last_heartbeat_at' => now(), 'lease_expires_at' => now()->addSeconds(20), 'lease_owner' => 'private-owner', 'last_error' => 'private-error']);
        $before = [$link->fresh()->getRawOriginal(), $connection->fresh()->getRawOriginal()];

        $response = $this->actingAs($owner)->getJson('/api/v1/monitoring')->assertOk()->assertJsonPath('summary.status', 'healthy')
            ->assertJsonPath('summary.connections_online', 2)->assertJsonPath('connections.0.name', '<img src=x onerror=alert(1)>');

        $this->assertSame(['key', 'kind', 'name', 'status', 'last_seen_at', 'issues'], array_keys($response->json('connections.0')));
        foreach (['private-session', 'private-response', 'private-login', 'private-position', 'private-access', 'private-refresh', 'private-owner', 'private-error', 'token_hash', 'account_state', 'payload'] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent());
        }
        $this->assertSame($before, [$link->fresh()->getRawOriginal(), $connection->fresh()->getRawOriginal()]);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_terminal_freshness_includes_the_heartbeat_boundary_and_requires_a_future_lease(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $link = TerminalLink::factory()->online()->create(['last_seen_at' => now()->subSeconds(30), 'lease_expires_at' => now()->addSecond()]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $link->id]);
        $this->actingAs(User::findOrFail($link->user_id))->getJson('/api/v1/monitoring')->assertOk()->assertJsonPath('connections.0.status', 'online');

        $link->update(['last_seen_at' => now()->subSeconds(31)]);
        $this->getJson('/api/v1/monitoring')->assertJsonPath('connections.0.status', 'offline');
        $link->update(['last_seen_at' => now()->addSecond()]);
        $this->getJson('/api/v1/monitoring')->assertJsonPath('connections.0.status', 'offline');
        $link->update(['last_seen_at' => now(), 'lease_expires_at' => now()]);
        $this->getJson('/api/v1/monitoring')->assertJsonPath('connections.0.status', 'offline');
        $link->update(['lease_expires_at' => null]);
        $this->getJson('/api/v1/monitoring')->assertJsonPath('connections.0.status', 'offline');
    }

    public function test_waiting_error_and_revoked_states_are_distinguished_from_fresh_heartbeats(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $link = TerminalLink::factory()->create(['user_id' => $owner->id]);
        $connection = CTraderConnection::factory()->create(['user_id' => $owner->id, 'status' => 'error', 'last_heartbeat_at' => now(), 'lease_expires_at' => now()->addMinute()]);
        $this->actingAs($owner)->getJson('/api/v1/monitoring')->assertOk()->assertJsonPath('connections.0.status', 'waiting')
            ->assertJsonPath('connections.1.status', 'error')->assertJsonPath('summary.connections_attention', 2)->assertJsonPath('summary.issues_total', 2);

        $link->update(['status' => 'revoked']);
        $connection->update(['status' => 'revoked']);
        $this->getJson('/api/v1/monitoring')->assertJsonPath('summary.status', 'idle')->assertJsonPath('summary.issues_total', 0)
            ->assertJsonPath('connections.0.status', 'revoked')->assertJsonPath('connections.1.status', 'revoked');
        $connection->update(['status' => 'connected', 'last_heartbeat_at' => now()->subSeconds(31)]);
        $this->getJson('/api/v1/monitoring')->assertJsonPath('connections.1.status', 'offline');
        $connection->update(['last_heartbeat_at' => now()->addMinute()]);
        $this->getJson('/api/v1/monitoring')->assertJsonPath('connections.1.status', 'offline');
        $connection->update(['last_heartbeat_at' => now(), 'lease_expires_at' => now()]);
        $this->getJson('/api/v1/monitoring')->assertJsonPath('connections.1.status', 'offline');
    }

    public function test_missing_continuity_and_trading_permission_are_warnings_even_with_an_online_heartbeat(): void
    {
        $link = TerminalLink::factory()->online()->create();
        $this->actingAs(User::findOrFail($link->user_id))->getJson('/api/v1/monitoring')->assertOk()
            ->assertJsonPath('connections.0.status', 'online')->assertJsonPath('connections.0.issues', ['terminal_snapshot_missing'])
            ->assertJsonPath('summary.status', 'attention');
        TerminalSnapshot::factory()->create(['terminal_link_id' => $link->id, 'continuity_ok' => false, 'account_state' => ['trade_allowed' => false, 'connected' => false]]);

        $this->getJson('/api/v1/monitoring')->assertJsonPath('connections.0.issues', ['terminal_continuity_lost', 'terminal_trading_disabled', 'terminal_broker_disconnected'])
            ->assertJsonPath('summary.connections_online', 1)->assertJsonPath('summary.connections_attention', 1)->assertJsonPath('summary.issues_total', 3);
    }

    public function test_command_counts_are_tenant_scoped_and_not_limited_to_a_recent_page(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $command = TerminalCommand::factory()->create(['status' => 'unknown']);
        $this->duplicateTerminal($command, array_fill(0, 74, ['status' => 'unknown']));
        $this->duplicateTerminal($command, [
            ['status' => 'queued', 'created_at' => now()->subSeconds(61)],
            ['status' => 'dispatched', 'created_at' => now()->subSeconds(61)],
            ['status' => 'retry_requested', 'created_at' => now()->subSeconds(61)],
            ['status' => 'queued', 'created_at' => now()->subSeconds(60)],
            ['status' => 'rejected', 'created_at' => now()->subDay()],
            ['status' => 'filled', 'created_at' => now()->subDay()],
        ]);
        $ctrader = CTraderCommand::factory()->create(['status' => 'unknown']);
        CTraderCommand::factory()->create(['ctrader_copy_id' => $ctrader->ctrader_copy_id, 'status' => 'submitting', 'created_at' => now()->subSeconds(61)]);
        TerminalCommand::factory()->create(['status' => 'unknown']);

        $response = $this->actingAs(User::findOrFail($command->user_id))->getJson('/api/v1/monitoring')->assertOk()
            ->assertJsonPath('summary.uncertain_commands', 75)->assertJsonPath('summary.pending_stale', 3);

        $issues = collect($response->json('issues'))->keyBy('code');
        $this->assertSame(75, $issues['terminal_uncertain_commands']['count']);
        $this->assertSame('critical', $issues['terminal_uncertain_commands']['severity']);
        $this->assertSame(3, $issues['terminal_pending_stale']['count']);
        $this->assertArrayNotHasKey('ctrader_uncertain_commands', $issues->all());
        $this->assertDatabaseHas('terminal_commands', ['id' => $command->id, 'status' => 'unknown']);
    }

    public function test_ctrader_pending_states_and_paper_failures_are_reported_without_payload_or_exceptions(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $command = CTraderCommand::factory()->create(['status' => 'unknown', 'error_code' => 'private-exception']);
        foreach (['prepared', 'submitting', 'submitted', 'accepted', 'partially_filled', 'retry_requested'] as $status) {
            CTraderCommand::factory()->create(['ctrader_copy_id' => $command->ctrader_copy_id, 'status' => $status, 'created_at' => now()->subSeconds(61)]);
        }
        CTraderCommand::factory()->create(['ctrader_copy_id' => $command->ctrader_copy_id, 'status' => 'accepted', 'created_at' => now()->subSeconds(60)]);
        $failed = $this->paperExecution($command, 'failed');
        $this->paperExecution($command, 'pending', now()->subSeconds(61));
        $this->paperExecution($command, 'pending', now()->subSeconds(60));

        $response = $this->actingAs(User::findOrFail($command->user_id))->getJson('/api/v1/monitoring')->assertOk()
            ->assertJsonPath('summary.uncertain_commands', 1)->assertJsonPath('summary.pending_stale', 7)->assertJsonPath('summary.paper_failed', 1);

        $issues = collect($response->json('issues'))->keyBy('code');
        $this->assertSame(6, $issues['ctrader_pending_stale']['count']);
        $this->assertSame('critical', $issues['paper_failed']['severity']);
        $this->assertSame(1, $issues['paper_pending_stale']['count']);
        $this->assertStringNotContainsString('private-exception', $response->getContent());
        $this->assertDatabaseHas('copy_executions', ['id' => $failed->id, 'status' => 'failed']);
    }

    public function test_latency_uses_valid_server_timestamps_and_nearest_rank_percentiles(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $end = now()->getTimestampMs();
        $command = TerminalCommand::factory()->create(['status' => 'filled', 'queued_at_ms' => $end - 1000, 'dispatched_at_ms' => $end - 1000, 'confirmed_at_ms' => $end - 1000]);
        $this->duplicateTerminal($command, [
            ['queued_at_ms' => $end - 1000, 'dispatched_at_ms' => $end - 990, 'confirmed_at_ms' => $end - 970],
            ['queued_at_ms' => $end - 1000, 'dispatched_at_ms' => $end - 980, 'confirmed_at_ms' => $end - 940],
            ['queued_at_ms' => $end - 1000, 'dispatched_at_ms' => $end - 900, 'confirmed_at_ms' => $end - 700],
            ['queued_at_ms' => null],
            ['dispatched_at_ms' => null],
            ['confirmed_at_ms' => null],
            ['queued_at_ms' => $end, 'dispatched_at_ms' => $end - 1, 'confirmed_at_ms' => $end],
            ['queued_at_ms' => $end - 100, 'dispatched_at_ms' => $end - 1, 'confirmed_at_ms' => $end - 2],
            ['confirmed_at_ms' => $end + 1],
            ['queued_at_ms' => $end - 86400002, 'dispatched_at_ms' => $end - 86400002, 'confirmed_at_ms' => $end - 86400001],
        ]);

        $response = $this->actingAs(User::findOrFail($command->user_id))->getJson('/api/v1/monitoring')->assertOk()->assertJsonPath('latency.samples', 4);

        $this->assertSame(['samples' => 4, 'p50_ms' => 10, 'p95_ms' => 100, 'max_ms' => 100], $response->json('latency.queue_wait'));
        $this->assertSame(['samples' => 4, 'p50_ms' => 20, 'p95_ms' => 200, 'max_ms' => 200], $response->json('latency.confirmation'));
        $this->assertSame(['samples' => 4, 'p50_ms' => 30, 'p95_ms' => 300, 'max_ms' => 300], $response->json('latency.total'));
        $this->assertSame(24, $response->json('latency.window_hours'));
    }

    public function test_latency_samples_the_latest_500_confirmations_rather_than_the_latest_ids(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $end = now()->getTimestampMs();
        $command = TerminalCommand::factory()->create(['status' => 'filled', 'queued_at_ms' => $end - 1001, 'dispatched_at_ms' => $end - 1000, 'confirmed_at_ms' => $end - 1000]);
        $this->duplicateTerminal($command, array_fill(0, 499, []));
        $this->duplicateTerminal($command, [['queued_at_ms' => $end - 1000000, 'dispatched_at_ms' => $end - 2000, 'confirmed_at_ms' => $end - 2000]]);

        $this->actingAs(User::findOrFail($command->user_id))->getJson('/api/v1/monitoring')->assertOk()->assertJsonPath('latency.samples', 500)
            ->assertJsonPath('latency.sample_limit', 500)->assertJsonPath('latency.queue_wait.max_ms', 1)->assertJsonPath('latency.total.p95_ms', 1);
    }

    public function test_latency_includes_exactly_24_hours_and_excludes_other_tenants(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $end = now()->subDay()->getTimestampMs();
        $command = TerminalCommand::factory()->create(['status' => 'filled', 'queued_at_ms' => $end, 'dispatched_at_ms' => $end, 'confirmed_at_ms' => $end]);
        TerminalCommand::factory()->create(['status' => 'filled', 'queued_at_ms' => $end - 100000, 'dispatched_at_ms' => $end, 'confirmed_at_ms' => $end]);

        $this->actingAs(User::findOrFail($command->user_id))->getJson('/api/v1/monitoring')->assertOk()->assertJsonPath('latency.samples', 1)
            ->assertJsonPath('latency.total.max_ms', 0);
    }

    /** @param list<array<string, mixed>> $changes */
    private function duplicateTerminal(TerminalCommand $command, array $changes): void
    {
        $attributes = $command->getRawOriginal();
        unset($attributes['id']);
        $rows = [];
        foreach ($changes as $change) {
            $rows[] = [...$attributes, 'command_id' => (string) Str::uuid(), ...$change];
        }
        DB::table('terminal_commands')->insert($rows);
    }

    private function paperExecution(CTraderCommand $command, string $status, ?DateTimeInterface $createdAt = null): CopyExecution
    {
        $rule = $command->copy->rule;
        $event = TradeEvent::create(['user_id' => $command->user_id, 'master_account_id' => $rule->master_account_id, 'event_id' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', Str::random()), 'position_ref' => (string) Str::uuid(), 'kind' => 'open', 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000]);

        return CopyExecution::create(['user_id' => $command->user_id, 'trade_event_id' => $event->id, 'copy_rule_id' => $rule->id, 'status' => $status, 'created_at' => $createdAt ?? now()]);
    }
}
