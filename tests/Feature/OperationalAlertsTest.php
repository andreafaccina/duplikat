<?php

namespace Tests\Feature;

use App\Console\Commands\ScanOperationalAlerts;
use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\OperationalAlert;
use App\Models\TerminalCommand;
use App\Models\TerminalLink;
use App\Models\TradeEvent;
use App\Models\TradingAccount;
use App\Models\User;
use App\Notifications\OperationalAlertNotification;
use App\Services\MonitoringSnapshot;
use App\Services\OperationalAlertDelivery;
use App\Services\OperationalAlerts;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class OperationalAlertsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_persistent_issue_activates_at_the_grace_boundary_only_once(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $link = TerminalLink::factory()->create();
        $alerts = app(OperationalAlerts::class);

        $this->assertTrue($alerts->scanUser($link->user_id));

        $this->assertDatabaseHas('operational_alerts', ['user_id' => $link->user_id, 'code' => 'connection_waiting', 'status' => 'pending', 'activated_at' => null]);
        $this->travel(119)->seconds();
        $alerts->scanUser($link->user_id);
        $this->assertDatabaseHas('operational_alerts', ['status' => 'pending']);
        $this->travel(1)->seconds();
        $alerts->scanUser($link->user_id);
        $alert = OperationalAlert::sole();
        $this->assertSame('active', $alert->status);
        $this->assertSame('2026-12-04T10:02:00+00:00', $alert->activated_at->toIso8601String());
        $this->assertSame('2026-12-04T10:00:00+00:00', $alert->first_seen_at->toIso8601String());
        $this->travel(60)->seconds();
        $alerts->scanUser($link->user_id);
        $this->assertDatabaseCount('operational_alerts', 1);
        $this->assertDatabaseHas('operational_alerts', ['id' => $alert->id, 'generation' => 1, 'status' => 'active', 'activated_at' => '2026-12-04 10:02:00']);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_resolution_and_reappearance_start_a_new_unread_generation_after_a_new_grace(): void
    {
        $this->freezeTime();
        config(['alerts.grace_seconds' => 0]);
        $link = TerminalLink::factory()->create();
        $scanner = app(OperationalAlerts::class);
        $scanner->scanUser($link->user_id);
        $alert = OperationalAlert::sole();
        $alert->update(['read_at' => now(), 'email_queued_at' => now()]);
        $link->update(['status' => 'revoked']);

        $scanner->scanUser($link->user_id);

        $this->assertSame('resolved', $alert->fresh()->status);
        $this->assertNotNull($alert->fresh()->resolved_at);
        $this->assertNotNull($alert->fresh()->activated_at);
        config(['alerts.grace_seconds' => 120]);
        $link->update(['status' => 'waiting']);
        $scanner->scanUser($link->user_id);
        $this->assertDatabaseHas('operational_alerts', ['id' => $alert->id, 'generation' => 2, 'status' => 'pending', 'activated_at' => null,
            'read_at' => null, 'email_queued_at' => null, 'resolved_at' => null]);
        $this->travel(120)->seconds();
        $scanner->scanUser($link->user_id);
        $this->assertDatabaseHas('operational_alerts', ['id' => $alert->id, 'generation' => 2, 'status' => 'active']);
        $this->assertDatabaseCount('operational_alerts', 1);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_a_transient_issue_disappears_without_a_public_alert_or_email(): void
    {
        $this->freezeTime();
        $link = TerminalLink::factory()->create();
        $scanner = app(OperationalAlerts::class);
        $scanner->scanUser($link->user_id);
        $this->travel(30)->seconds();
        $link->update(['status' => 'revoked']);

        $scanner->scanUser($link->user_id);

        $this->assertDatabaseHas('operational_alerts', ['status' => 'resolved', 'activated_at' => null]);
        $this->assertSame(0, OperationalAlert::whereNotNull('activated_at')->count());
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_updated_issue_counts_preserve_read_state_and_do_not_create_more_alerts(): void
    {
        $this->freezeTime();
        config(['alerts.grace_seconds' => 0]);
        $command = TerminalCommand::factory()->create(['status' => 'unknown']);
        $scanner = app(OperationalAlerts::class);
        $scanner->scanUser($command->user_id);
        $alert = OperationalAlert::where('code', 'terminal_uncertain_commands')->sole();
        $alert->update(['read_at' => now()]);
        TerminalCommand::factory()->create(['terminal_copy_id' => $command->terminal_copy_id, 'status' => 'unknown']);

        $scanner->scanUser($command->user_id);

        $this->assertDatabaseHas('operational_alerts', ['id' => $alert->id, 'issue_count' => 2, 'generation' => 1, 'status' => 'active', 'severity' => 'critical', 'source' => 'terminals']);
        $this->assertNotNull($alert->fresh()->read_at);
        $this->assertSame(1, OperationalAlert::where('code', 'terminal_uncertain_commands')->count());
    }

    public function test_scanning_one_tenant_cannot_resolve_or_update_another_tenant_alert(): void
    {
        $this->freezeTime();
        config(['alerts.grace_seconds' => 0]);
        $own = TerminalLink::factory()->create();
        $foreign = OperationalAlert::factory()->create(['fingerprint' => 'terminals:'.$own->id.':connection_waiting']);
        $before = $foreign->fresh()->getRawOriginal();

        app(OperationalAlerts::class)->scanUser($own->user_id);

        $this->assertSame($before, $foreign->fresh()->getRawOriginal());
        $this->assertDatabaseCount('operational_alerts', 2);
        $this->assertDatabaseHas('operational_alerts', ['user_id' => $own->user_id, 'code' => 'connection_waiting', 'status' => 'active']);
    }

    public function test_an_activation_rolls_back_if_queuing_its_delivery_fails(): void
    {
        $this->freezeTime();
        $link = TerminalLink::factory()->create();
        $scanner = app(OperationalAlerts::class);
        $scanner->scanUser($link->user_id);
        $this->travel(120)->seconds();
        $this->mock(OperationalAlertDelivery::class)->shouldReceive('enqueue')->once()->andThrow(new RuntimeException('Delivery queue unavailable'));

        try {
            $scanner->scanUser($link->user_id);
            $this->fail('The failed outbox enqueue must abort activation.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Delivery queue unavailable', $exception->getMessage());
        }

        $this->assertDatabaseHas('operational_alerts', ['user_id' => $link->user_id, 'status' => 'pending', 'activated_at' => null]);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertTrue(Cache::lock('operational-alerts:user:'.$link->user_id, 120)->get(fn (): bool => true));
    }

    public function test_a_tenant_already_being_scanned_is_skipped_without_creating_alerts(): void
    {
        $link = TerminalLink::factory()->create();
        $lock = Cache::lock('operational-alerts:user:'.$link->user_id, 120);
        $lock->get();

        $this->assertFalse(app(OperationalAlerts::class)->scanUser($link->user_id));

        $this->assertDatabaseCount('operational_alerts', 0);
        $lock->release();
    }

    public function test_only_a_new_activation_queues_an_opted_in_email_for_each_generation(): void
    {
        $this->freezeTime();
        Notification::fake();
        config(['alerts.grace_seconds' => 0, 'alerts.email_enabled' => true, 'mail.default' => 'smtp']);
        $owner = User::factory()->create();
        $owner->forceFill(['operational_email_enabled' => true, 'operational_email_min_severity' => 'warning'])->save();
        $link = TerminalLink::factory()->create(['user_id' => $owner->id]);
        $scanner = app(OperationalAlerts::class);

        $scanner->scanUser($owner->id);
        $scanner->scanUser($owner->id);

        Notification::assertSentToTimes($owner, OperationalAlertNotification::class, 1);
        $this->assertNotNull(OperationalAlert::sole()->email_queued_at);
        $link->update(['status' => 'revoked']);
        $scanner->scanUser($owner->id);
        $link->update(['status' => 'waiting']);
        $scanner->scanUser($owner->id);
        Notification::assertSentToTimes($owner, OperationalAlertNotification::class, 2);
        $this->assertSame(2, OperationalAlert::sole()->generation);
    }

    public function test_losing_the_lease_after_enqueue_rolls_back_both_activation_and_database_job(): void
    {
        $this->freezeTime();
        config(['alerts.grace_seconds' => 0, 'alerts.email_enabled' => true, 'mail.default' => 'smtp']);
        $owner = User::factory()->create();
        $owner->forceFill(['operational_email_enabled' => true, 'operational_email_min_severity' => 'warning'])->save();
        TerminalLink::factory()->create(['user_id' => $owner->id]);
        $delivery = app(OperationalAlertDelivery::class);
        $this->mock(OperationalAlertDelivery::class)->shouldReceive('enqueue')->once()->andReturnUsing(function (OperationalAlert $alert) use ($delivery): void {
            $delivery->enqueue($alert);
            $this->travel(121)->seconds();
        });

        try {
            app(OperationalAlerts::class)->scanUser($owner->id);
            $this->fail('A lease lost after enqueue must roll back the database outbox.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Operational alert scan lease expired.', $exception->getMessage());
        }

        $this->assertDatabaseCount('operational_alerts', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_an_expired_tenant_lease_cannot_commit_a_snapshot(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $this->mock(MonitoringSnapshot::class)->shouldReceive('forUser')->once()->with($owner->id)->andReturnUsing(function (): array {
            $this->travel(121)->seconds();

            return ['issues' => []];
        });
        $alert = OperationalAlert::factory()->create(['user_id' => $owner->id]);

        try {
            app(OperationalAlerts::class)->scanUser($owner->id);
            $this->fail('An expired lease must not resolve an alert.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Operational alert scan lease expired.', $exception->getMessage());
        }

        $this->assertSame('active', $alert->fresh()->status);
    }

    public function test_the_scanner_respects_its_bound_and_round_robin_cursor(): void
    {
        config(['alerts.grace_seconds' => 0]);
        $links = TerminalLink::factory()->count(3)->create();
        $inactive = User::factory()->create();

        $this->artisan('alerts:scan', ['--limit' => 2])->assertSuccessful();

        $this->assertSame(2, OperationalAlert::count());
        $this->assertSame($links[1]->user_id, Cache::get(ScanOperationalAlerts::CursorKey));
        $this->artisan('alerts:scan', ['--limit' => 2])->assertSuccessful();
        $this->assertSame(3, OperationalAlert::count());
        $this->assertSame($links[2]->user_id, Cache::get(ScanOperationalAlerts::CursorKey));
        $this->artisan('alerts:scan', ['--limit' => 1])->assertSuccessful();
        $this->assertSame($links[0]->user_id, Cache::get(ScanOperationalAlerts::CursorKey));
        $this->assertDatabaseMissing('operational_alerts', ['user_id' => $inactive->id]);
    }

    public function test_paper_only_failures_are_detected_without_a_broker_connection(): void
    {
        config(['alerts.grace_seconds' => 0]);
        $owner = User::factory()->create();
        $accounts = [];
        foreach (['master', 'follower'] as $name) {
            $accounts[] = TradingAccount::create(['user_id' => $owner->id, 'name' => $name, 'platform' => 'paper', 'broker' => 'Paper', 'login' => $name]);
        }
        $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $accounts[0]->id, 'follower_account_id' => $accounts[1]->id, 'symbols' => ['EURUSD']]);
        $event = TradeEvent::create(['user_id' => $owner->id, 'master_account_id' => $accounts[0]->id, 'event_id' => (string) Str::uuid(), 'payload_hash' => hash('sha256', 'paper'),
            'position_ref' => 'paper_failure', 'kind' => 'open', 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000]);
        CopyExecution::create(['user_id' => $owner->id, 'trade_event_id' => $event->id, 'copy_rule_id' => $rule->id, 'status' => 'failed', 'reason' => 'queue_attempts_exhausted']);

        $this->artisan('alerts:scan')->assertSuccessful();

        $this->assertDatabaseHas('operational_alerts', ['user_id' => $owner->id, 'code' => 'paper_failed', 'severity' => 'critical', 'status' => 'active']);
    }

    public function test_unknown_commands_after_revocation_are_still_candidates_and_can_resolve(): void
    {
        config(['alerts.grace_seconds' => 0]);
        $command = TerminalCommand::factory()->create(['status' => 'unknown']);
        TerminalLink::where('user_id', $command->user_id)->update(['status' => 'revoked']);

        $this->artisan('alerts:scan')->assertSuccessful();

        $alert = OperationalAlert::sole();
        $this->assertSame('terminal_uncertain_commands', $alert->code);
        $command->update(['status' => 'filled']);
        $this->artisan('alerts:scan')->assertSuccessful();
        $this->assertSame('resolved', $alert->fresh()->status);
    }

    public function test_disabled_or_overlapping_runs_do_not_change_alerts_or_the_cursor(): void
    {
        TerminalLink::factory()->create();
        config(['alerts.enabled' => false]);
        $this->artisan('alerts:scan')->assertSuccessful();
        $this->assertDatabaseCount('operational_alerts', 0);
        $this->assertNull(Cache::get(ScanOperationalAlerts::CursorKey));
        config(['alerts.enabled' => true]);
        $lock = Cache::lock(ScanOperationalAlerts::LockKey, 300);
        $lock->get();

        $this->artisan('alerts:scan')->assertSuccessful();

        $this->assertDatabaseCount('operational_alerts', 0);
        $this->assertNull(Cache::get(ScanOperationalAlerts::CursorKey));
        $lock->release();
        $this->artisan('alerts:scan', ['--limit' => 0])->assertExitCode(2);
        $this->artisan('alerts:scan', ['--limit' => 1001])->assertExitCode(2);
    }

    public function test_a_failed_tenant_does_not_block_progress_and_logs_no_exception_message(): void
    {
        $links = TerminalLink::factory()->count(2)->create();
        $this->mock(MonitoringSnapshot::class)->shouldReceive('forUser')->with($links[0]->user_id)->once()->andThrow(new RuntimeException('PRIVATE_PROVIDER_CREDENTIAL'));
        app(MonitoringSnapshot::class)->shouldReceive('forUser')->with($links[1]->user_id)->once()->andReturn(['issues' => []]);
        Log::spy();

        $this->artisan('alerts:scan', ['--limit' => 2])->assertFailed();

        $this->assertSame($links[1]->user_id, Cache::get(ScanOperationalAlerts::CursorKey));
        Log::shouldHaveReceived('warning')->once()->with('operational_alerts.scan_failed', ['user_id' => $links[0]->user_id, 'exception_type' => RuntimeException::class]);
    }
}
