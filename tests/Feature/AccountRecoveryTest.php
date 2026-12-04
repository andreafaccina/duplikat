<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetAccountPassword;
use App\Services\Security\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class AccountRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private function resetData(User $user, string $token): array
    {
        return ['email' => $user->email, 'token' => $token, 'password' => 'NewPassword12345!', 'password_confirmation' => 'NewPassword12345!'];
    }

    public function test_forgot_password_is_generic_normalizes_email_and_does_not_expose_a_token(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'owner@example.test']);
        $known = $this->postJson('/api/v1/forgot-password', ['email' => ' OWNER@example.test '])->assertAccepted();
        $unknown = $this->postJson('/api/v1/forgot-password', ['email' => 'unknown@example.test'])->assertAccepted();
        $this->assertSame($known->json(), $unknown->json());
        Notification::assertSentTo($user, ResetAccountPassword::class);
        Notification::assertCount(1);
        $token = Notification::sent($user, ResetAccountPassword::class)->first()->token;
        $this->assertStringNotContainsString($token, $known->getContent());
        $stored = DB::table('password_reset_tokens')->where('email', $user->email)->first();
        $this->assertNotSame($token, $stored->token);
        $this->assertTrue(Hash::check($token, $stored->token));
    }

    public function test_reset_is_single_use_retains_mfa_and_revokes_old_browser_sessions(): void
    {
        $secret = app(Totp::class)->secret();
        $user = User::factory()->create(['password' => 'OldPassword12345!', 'auth_version' => 3, 'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(), 'two_factor_last_step' => 10, 'two_factor_recovery_codes' => [hash('sha256', 'backup')],
            'two_factor_pending_secret' => app(Totp::class)->secret(), 'two_factor_pending_nonce' => str_repeat('a', 64), 'two_factor_pending_expires_at' => now()->addMinutes(10)]);
        $token = Password::broker()->createToken($user);
        $this->postJson('/api/v1/reset-password', $this->resetData($user, $token))->assertOk()->assertJsonMissingPath('user');
        $user->refresh();
        $this->assertTrue(Hash::check('NewPassword12345!', $user->password));
        $this->assertSame(4, $user->auth_version);
        $this->assertSame($secret, $user->two_factor_secret);
        $this->assertNotNull($user->two_factor_confirmed_at);
        $this->assertCount(1, $user->two_factor_recovery_codes);
        $this->assertNull($user->two_factor_pending_secret);
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->getJson('/api/v1/overview')->assertUnauthorized();
        $this->postJson('/api/v1/reset-password', $this->resetData($user, $token))->assertUnprocessable();
        $this->actingAs($user)->withSession(['auth.version' => 3])->getJson('/api/v1/overview')->assertUnauthorized()->assertJsonStructure(['csrf_token']);
        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'NewPassword12345!'])->assertAccepted()->assertJsonPath('two_factor_required', true);
    }

    public function test_expired_or_wrong_user_token_cannot_change_a_password(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['password' => 'OldPassword12345!']);
        $foreign = User::factory()->create(['password' => 'ForeignPassword123!']);
        $token = Password::broker()->createToken($user);
        $this->postJson('/api/v1/reset-password', $this->resetData($foreign, $token))->assertUnprocessable();
        $this->travel(61)->minutes();
        $this->postJson('/api/v1/reset-password', $this->resetData($user, $token))->assertUnprocessable();
        $this->assertTrue(Hash::check('OldPassword12345!', $user->fresh()->password));
        $this->assertTrue(Hash::check('ForeignPassword123!', $foreign->fresh()->password));
        $this->assertSame(0, $user->fresh()->auth_version);
    }

    public function test_password_change_keeps_current_browser_and_invalidates_previous_reset_links(): void
    {
        $user = User::factory()->create(['password' => 'OldPassword12345!']);
        $token = Password::broker()->createToken($user);
        $notification = new ResetAccountPassword($token);
        $this->actingAs($user);
        $data = ['current_password' => 'OldPassword12345!', 'password' => 'NewPassword12345!', 'password_confirmation' => 'NewPassword12345!'];
        $this->patchJson('/api/v1/security/password', [...$data, 'current_password' => 'wrong'])->assertUnprocessable();
        $this->patchJson('/api/v1/security/password', $data)->assertOk()->assertJsonStructure(['csrf_token']);
        $this->getJson('/api/v1/overview')->assertOk();
        $this->assertSame(1, $user->fresh()->auth_version);
        $this->assertTrue(Hash::check('NewPassword12345!', $user->fresh()->password));
        $this->assertDatabaseHas('audit_entries', ['user_id' => $user->id, 'action' => 'security.password_changed']);
        $this->assertFalse($notification->shouldSend($user->fresh(), 'mail'));
        $this->postJson('/api/v1/reset-password', $this->resetData($user, $token))->assertUnprocessable();
    }

    public function test_password_change_requires_a_fresh_second_factor_when_mfa_is_active(): void
    {
        $this->freezeTime();
        $secret = app(Totp::class)->secret();
        $user = User::factory()->create(['password' => 'OldPassword12345!', 'two_factor_secret' => $secret, 'two_factor_confirmed_at' => now(), 'auth_version' => 1]);
        $this->actingAs($user)->withSession(['auth.version' => 1]);
        $data = ['current_password' => 'OldPassword12345!', 'password' => 'NewPassword12345!', 'password_confirmation' => 'NewPassword12345!'];
        $this->patchJson('/api/v1/security/password', $data)->assertUnprocessable();
        $this->patchJson('/api/v1/security/password', [...$data, 'code' => app(Totp::class)->code($secret, now()->getTimestamp())])->assertOk();
        $this->assertNotNull($user->fresh()->two_factor_confirmed_at);
        $this->assertSame(2, $user->fresh()->auth_version);
        $this->getJson('/api/v1/security')->assertOk()->assertJsonPath('two_factor_enabled', true);
    }

    public function test_reset_email_is_encrypted_in_a_separate_durable_queue_and_stale_delivery_is_skipped(): void
    {
        config(['mail.default' => 'array']);
        $user = User::factory()->create();
        $token = Password::broker()->createToken($user);
        $user->sendPasswordResetNotification($token);
        $job = DB::table('jobs')->sole();
        $this->assertSame('notifications', $job->queue);
        $this->assertStringNotContainsString($token, $job->payload);
        $payload = json_decode($job->payload, true, flags: JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(ResetAccountPassword::class, $payload['data']['command']);
        Password::broker()->deleteToken($user);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'notifications', '--once' => true])->assertSuccessful();
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_password_reset_link_uses_configured_origin(): void
    {
        config(['app.url' => 'https://duplikat.example']);
        $user = User::factory()->create(['email' => 'owner@example.test']);
        $notification = new ResetAccountPassword(str_repeat('a', 64));
        $this->assertStringStartsWith('https://duplikat.example/?reset_token=', $notification->resetUrl($user));
        $this->assertStringContainsString('email=owner%40example.test', $notification->resetUrl($user));
    }

    public function test_login_throttle_normalizes_whitespace_and_case_before_selecting_the_email_bucket(): void
    {
        User::factory()->create(['email' => 'owner@example.test']);
        foreach (['owner@example.test', ' owner@example.test', 'owner@example.test ', ' OWNER@example.test ', '  owner@example.test'] as $email) {
            $this->postJson('/api/v1/login', ['email' => $email, 'password' => 'wrong'])->assertUnprocessable();
        }
        $this->postJson('/api/v1/login', ['email' => 'owner@example.test  ', 'password' => 'wrong'])->assertTooManyRequests();
    }
}
