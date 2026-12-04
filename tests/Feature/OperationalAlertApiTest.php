<?php

namespace Tests\Feature;

use App\Models\OperationalAlert;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class OperationalAlertApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_alert_endpoints_require_a_current_authenticated_session(): void
    {
        $this->getJson('/api/v1/alerts')->assertUnauthorized();
        $this->getJson('/api/v1/alert-preferences')->assertUnauthorized();
        $this->patchJson('/api/v1/alerts/1/read', ['generation' => 1])->assertUnauthorized();
        $this->patchJson('/api/v1/alert-preferences', [])->assertUnauthorized();
        $owner = User::factory()->create();
        $this->actingAs($owner)->withSession(['auth.version' => 0])->getJson('/api/v1/alerts')->assertOk();
        $owner->forceFill(['auth_version' => 1])->save();
        $this->actingAs($owner->fresh())->getJson('/api/v1/alerts')->assertUnauthorized();
    }

    public function test_only_activated_own_alerts_are_exposed_with_cursor_pagination_and_new_occurrences_first(): void
    {
        $this->freezeTime();
        $owner = User::factory()->unverified()->create();
        $reopened = OperationalAlert::factory()->create(['user_id' => $owner->id, 'generation' => 2, 'activated_at' => now()]);
        OperationalAlert::factory()->count(51)->create(['user_id' => $owner->id, 'activated_at' => now()->subMinute()]);
        OperationalAlert::factory()->pending()->create(['user_id' => $owner->id]);
        $foreign = OperationalAlert::factory()->create();

        $response = $this->actingAs($owner)->getJson('/api/v1/alerts?user_id='.$foreign->user_id)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $response->assertJsonCount(50, 'data')->assertJsonPath('data.0.id', $reopened->id)->assertJsonPath('unread_count', 52);
        $this->assertSame(['id', 'code', 'source', 'entity_id', 'severity', 'issue_count', 'status', 'generation', 'first_seen_at', 'last_seen_at', 'activated_at', 'resolved_at', 'read_at'], array_keys($response->json('data.0')));
        $this->getJson('/api/v1/alerts?cursor='.urlencode($response->json('next_cursor')))->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_reading_is_idempotent_and_does_not_resolve_an_anomaly_or_modify_another_users_alert(): void
    {
        $this->freezeTime();
        $alert = OperationalAlert::factory()->create();
        $resolved = OperationalAlert::factory()->resolved()->create(['user_id' => $alert->user_id]);
        $foreign = OperationalAlert::factory()->create();
        $this->actingAs(User::findOrFail($alert->user_id));

        $response = $this->patchJson('/api/v1/alerts/'.$alert->id.'/read', ['generation' => 1])->assertOk()->assertJsonPath('alert.status', 'active')->assertJsonPath('unread_count', 1);

        $readAt = $response->json('alert.read_at');
        $this->travel(1)->minute();
        $this->patchJson('/api/v1/alerts/'.$alert->id.'/read', ['generation' => 1])->assertOk()->assertJsonPath('alert.read_at', $readAt);
        $this->patchJson('/api/v1/alerts/'.$resolved->id.'/read', ['generation' => 1])->assertOk()->assertJsonPath('alert.status', 'resolved')->assertJsonPath('unread_count', 0);
        $this->assertDatabaseHas('operational_alerts', ['id' => $foreign->id, 'read_at' => null]);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_foreign_pending_and_new_occurrences_cannot_be_marked_read_from_an_old_view(): void
    {
        $alert = OperationalAlert::factory()->create(['generation' => 2]);
        $foreign = OperationalAlert::factory()->create();
        $pending = OperationalAlert::factory()->pending()->create(['user_id' => $alert->user_id]);
        $this->actingAs(User::findOrFail($alert->user_id));

        $this->patchJson('/api/v1/alerts/'.$alert->id.'/read', ['generation' => 1])->assertConflict();
        $this->patchJson('/api/v1/alerts/'.$foreign->id.'/read', ['generation' => 1])->assertNotFound();
        $this->patchJson('/api/v1/alerts/'.$pending->id.'/read', ['generation' => 1])->assertNotFound();
        $this->patchJson('/api/v1/alerts/'.$alert->id.'/read', ['generation' => 0])->assertUnprocessable()->assertJsonValidationErrors('generation');

        $this->assertDatabaseHas('operational_alerts', ['id' => $alert->id, 'read_at' => null, 'status' => 'active']);
    }

    public function test_email_preferences_default_off_are_scoped_validated_and_audited_without_changing_privileges(): void
    {
        config(['alerts.email_enabled' => true, 'mail.default' => 'smtp']);
        $owner = User::factory()->create();
        $foreign = User::factory()->create();
        $this->actingAs($owner)->getJson('/api/v1/alert-preferences')->assertOk()->assertExactJson(['email_enabled' => false, 'email_min_severity' => 'critical', 'email_available' => true]);
        $this->patchJson('/api/v1/alert-preferences', ['email_enabled' => true, 'email_min_severity' => 'urgent'])->assertUnprocessable()->assertJsonValidationErrors('email_min_severity');

        $this->patchJson('/api/v1/alert-preferences', ['email_enabled' => true, 'email_min_severity' => 'warning', 'user_id' => $foreign->id, 'is_admin' => true])->assertOk()->assertJsonPath('email_enabled', true);

        $this->assertDatabaseHas('users', ['id' => $owner->id, 'operational_email_enabled' => true, 'operational_email_min_severity' => 'warning', 'is_admin' => false]);
        $this->assertDatabaseHas('users', ['id' => $foreign->id, 'operational_email_enabled' => false]);
        $this->assertDatabaseHas('audit_entries', ['user_id' => $owner->id, 'action' => 'alerts.preferences_updated']);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_unverified_or_disabled_delivery_cannot_enable_email_but_disabling_is_always_allowed(): void
    {
        config(['alerts.email_enabled' => true, 'mail.default' => 'smtp']);
        $owner = User::factory()->unverified()->create(['operational_email_enabled' => true]);
        $this->actingAs($owner)->patchJson('/api/v1/alert-preferences', ['email_enabled' => true, 'email_min_severity' => 'critical'])->assertUnprocessable()->assertJsonValidationErrors('email_enabled');
        config(['alerts.email_enabled' => false]);

        $this->patchJson('/api/v1/alert-preferences', ['email_enabled' => false, 'email_min_severity' => 'critical'])->assertOk()->assertJsonPath('email_enabled', false)->assertJsonPath('email_available', false);

        $this->assertDatabaseHas('users', ['id' => $owner->id, 'operational_email_enabled' => false]);
        $verified = User::factory()->create();
        $this->actingAs($verified)->patchJson('/api/v1/alert-preferences', ['email_enabled' => true, 'email_min_severity' => 'critical'])->assertUnprocessable();
        config(['alerts.email_enabled' => true, 'mail.default' => 'log']);
        $this->getJson('/api/v1/alert-preferences')->assertJsonPath('email_available', false);
    }

    public function test_registration_cannot_opt_in_to_operational_emails_without_the_preference_flow(): void
    {
        Notification::fake();
        $this->postJson('/api/v1/register', ['name' => 'Alerts user', 'email' => 'alerts@example.test', 'password' => 'NewPassword12345!', 'password_confirmation' => 'NewPassword12345!',
            'operational_email_enabled' => true, 'operational_email_min_severity' => 'warning'])->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'alerts@example.test', 'operational_email_enabled' => false, 'operational_email_min_severity' => 'critical']);
        Notification::assertCount(1);
    }
}
