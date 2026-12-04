<?php

namespace Tests\Feature;

use App\Models\OperationalAlert;
use App\Models\User;
use App\Notifications\OperationalAlertNotification;
use App\Services\OperationalAlertDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OperationalAlertEmailTest extends TestCase
{
    use RefreshDatabase;

    private function mailConfiguration(): void
    {
        config(['alerts.email_enabled' => true, 'mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'array'], 'app.url' => 'https://duplikat.example']);
    }

    /** @return array{User, OperationalAlert} */
    private function optedInAlert(array $changes = []): array
    {
        $this->freezeTime();
        $this->mailConfiguration();
        $owner = User::factory()->create(['operational_email_enabled' => true]);
        $alert = OperationalAlert::factory()->create(['user_id' => $owner->id, 'severity' => 'critical', 'code' => 'paper_failed', ...$changes]);

        return [$owner, $alert];
    }

    public function test_an_email_is_queued_once_encrypted_and_a_real_worker_renders_only_safe_content_to_memory(): void
    {
        [, $alert] = $this->optedInAlert(['fingerprint' => 'internal-fingerprint-not-for-mail']);
        $delivery = app(OperationalAlertDelivery::class);

        $delivery->enqueue($alert);
        $delivery->enqueue($alert);

        $job = DB::table('jobs')->sole();
        $this->assertSame('notifications', $job->queue);
        $payload = json_decode($job->payload, true, flags: JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(OperationalAlertNotification::class, $payload['data']['command']);
        $this->assertNotNull($alert->fresh()->email_queued_at);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'notifications', '--once' => true])->assertSuccessful();
        $messages = Mail::mailer('smtp')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $body = $messages->first()->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('https://duplikat.example/?alerts=1', $body);
        $this->assertStringContainsString('esaurimento dei tentativi', $body);
        $this->assertStringNotContainsString('internal-fingerprint-not-for-mail', $body);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_a_rollback_removes_both_the_delivery_marker_and_its_database_queue_entry(): void
    {
        [, $alert] = $this->optedInAlert();
        DB::beginTransaction();
        app(OperationalAlertDelivery::class)->enqueue($alert);
        $this->assertDatabaseCount('jobs', 1);

        DB::rollBack();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertNull($alert->fresh()->email_queued_at);
    }

    public function test_global_and_user_opt_in_and_severity_are_required_before_queueing(): void
    {
        [$owner, $alert] = $this->optedInAlert(['severity' => 'warning']);
        $delivery = app(OperationalAlertDelivery::class);
        $delivery->enqueue($alert);
        $this->assertDatabaseCount('jobs', 0);
        $owner->forceFill(['operational_email_min_severity' => 'warning', 'operational_email_enabled' => false])->save();
        $delivery->enqueue($alert);
        $this->assertDatabaseCount('jobs', 0);
        $owner->forceFill(['operational_email_enabled' => true])->save();
        config(['alerts.email_enabled' => false]);
        $delivery->enqueue($alert);
        $this->assertDatabaseCount('jobs', 0);

        config(['alerts.email_enabled' => true]);
        $delivery->enqueue($alert);

        $this->assertDatabaseCount('jobs', 1);
    }

    public static function staleNotifications(): array
    {
        return ['opt out' => ['opt_out'], 'email unverified' => ['unverified'], 'delivery disabled' => ['disabled'],
            'recovered anomaly' => ['resolved'], 'new generation' => ['generation'], 'expired alert email' => ['expired'], 'higher severity threshold' => ['threshold']];
    }

    #[DataProvider('staleNotifications')]
    public function test_the_worker_discards_a_notification_that_is_no_longer_eligible(string $change): void
    {
        [$owner, $alert] = $this->optedInAlert();
        app(OperationalAlertDelivery::class)->enqueue($alert);
        match ($change) {
            'opt_out' => $owner->forceFill(['operational_email_enabled' => false])->save(),
            'unverified' => $owner->forceFill(['email_verified_at' => null])->save(),
            'disabled' => config(['alerts.email_enabled' => false]),
            'resolved' => $alert->update(['status' => 'resolved', 'resolved_at' => now()]),
            'generation' => $alert->update(['generation' => 2]),
            'expired' => $this->travel(61)->minutes(),
            'threshold' => $alert->update(['severity' => 'warning']),
        };

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'notifications', '--once' => true])->assertSuccessful();

        $this->assertCount(0, Mail::mailer('smtp')->getSymfonyTransport()->messages());
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_a_notification_cannot_be_delivered_to_another_account_or_from_an_old_generation(): void
    {
        [$owner, $alert] = $this->optedInAlert();
        $foreign = User::factory()->create(['operational_email_enabled' => true]);
        $notification = new OperationalAlertNotification($alert->id, 1);

        $this->assertFalse($notification->shouldSend($foreign, 'mail'));
        $this->assertTrue($notification->shouldSend($owner, 'mail'));
        $alert->update(['generation' => 2]);
        app(OperationalAlertDelivery::class)->enqueue($alert);
        $this->assertFalse($notification->shouldSend($owner, 'mail'));
    }
}
