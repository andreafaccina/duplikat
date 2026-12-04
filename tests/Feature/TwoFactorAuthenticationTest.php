<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\VerifyAccountEmail;
use App\Services\Security\Totp;
use Illuminate\Auth\Events\Validated;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TwoFactorAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'StrongPassword123!';

    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private const RECOVERY = '012345-6789ab-cdef01-234567';

    private function enabledUser(): User
    {
        $this->freezeTime();

        return User::factory()->create(['password' => Hash::make(self::PASSWORD), 'auth_version' => 1,
            'two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()->subMinute(),
            'two_factor_last_step' => intdiv(now()->getTimestamp(), 30) - 1,
            'two_factor_recovery_codes' => [hash('sha256', self::RECOVERY)]]);
    }

    private function pending(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertAccepted()
            ->assertJsonPath('two_factor_required', true)->assertJsonMissingPath('user')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertGuest();
    }

    private function code(): string
    {
        return app(Totp::class)->code(self::SECRET, now()->getTimestamp());
    }

    public function test_password_alone_does_not_authenticate_and_valid_totp_completes_the_login(): void
    {
        $user = $this->enabledUser();
        $this->pending($user);
        $this->getJson('/api/v1/overview')->assertUnauthorized();

        $this->postJson('/api/v1/two-factor/challenge', ['code' => $this->code()])->assertOk()->assertJsonPath('user.id', $user->id)->assertJsonMissingPath('user.two_factor_secret');

        $this->assertAuthenticatedAs($user);
        $this->assertSame(intdiv(now()->getTimestamp(), 30), $user->fresh()->two_factor_last_step);
        $this->getJson('/api/v1/security')->assertOk()->assertJsonPath('two_factor_enabled', true)->assertJsonPath('recovery_codes_remaining', 1);
    }

    public function test_totp_cannot_be_replayed_in_another_login(): void
    {
        $user = $this->enabledUser();
        $code = $this->code();
        $this->pending($user);
        $this->postJson('/api/v1/two-factor/challenge', ['code' => $code])->assertOk();
        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->pending($user);

        $this->postJson('/api/v1/two-factor/challenge', ['code' => $code])->assertUnprocessable()->assertJsonValidationErrors('code');

        $this->assertGuest();
        $this->travel(30)->seconds();
        $this->postJson('/api/v1/two-factor/challenge', ['code' => $this->code()])->assertOk();
    }

    public function test_recovery_code_is_consumed_once_and_never_appears_in_user_payloads(): void
    {
        $user = $this->enabledUser();
        $this->pending($user);
        $this->postJson('/api/v1/two-factor/challenge', ['code' => null, 'recovery_code' => strtoupper(self::RECOVERY)])->assertOk();
        $this->assertSame([], $user->fresh()->two_factor_recovery_codes);
        $response = $this->getJson('/api/v1/overview')->assertOk()->assertJsonMissingPath('user.two_factor_recovery_codes')->assertJsonMissingPath('user.auth_version');
        $this->assertStringNotContainsString(self::RECOVERY, $response->getContent());
        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->pending($user);

        $this->postJson('/api/v1/two-factor/challenge', ['recovery_code' => self::RECOVERY])->assertUnprocessable();

        $this->assertGuest();
    }

    public function test_challenge_expires_and_cannot_survive_a_security_version_change(): void
    {
        $user = $this->enabledUser();
        $this->pending($user);
        $this->travel(301)->seconds();
        $this->postJson('/api/v1/two-factor/challenge', ['code' => $this->code()])->assertUnauthorized();
        $this->pending($user);
        User::whereKey($user->id)->update(['auth_version' => 2]);

        $this->postJson('/api/v1/two-factor/challenge', ['code' => $this->code()])->assertUnauthorized();

        $this->assertGuest();
    }

    public function test_five_wrong_challenges_are_persisted_then_require_password_login_again(): void
    {
        $user = $this->enabledUser();
        $this->pending($user);
        $wrong = $this->code() === '000000' ? '111111' : '000000';
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/two-factor/challenge', ['code' => $wrong])->assertUnprocessable();
        }

        $this->postJson('/api/v1/two-factor/challenge', ['code' => $this->code()])->assertUnauthorized();

        $this->assertGuest();
    }

    public function test_challenge_requires_exactly_one_factor_and_ignores_client_user_identifiers(): void
    {
        $user = $this->enabledUser();
        $other = User::factory()->create();
        $this->pending($user);
        $this->postJson('/api/v1/two-factor/challenge', [])->assertUnprocessable();
        $this->postJson('/api/v1/two-factor/challenge', ['code' => $this->code(), 'recovery_code' => self::RECOVERY])->assertUnprocessable();

        $this->postJson('/api/v1/two-factor/challenge', ['code' => $this->code(), 'user_id' => $other->id])->assertOk()->assertJsonPath('user.id', $user->id);
    }

    public function test_cancelled_challenge_does_not_authenticate(): void
    {
        $user = $this->enabledUser();
        $this->pending($user);
        $this->deleteJson('/api/v1/two-factor/challenge')->assertOk()->assertJsonStructure(['csrf_token']);
        $this->postJson('/api/v1/two-factor/challenge', ['code' => $this->code()])->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_enrollment_requires_password_then_confirmation_and_returns_recovery_codes_once(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $this->actingAs($user);
        $this->postJson('/api/v1/security/two-factor/setup', ['current_password' => 'wrong'])->assertUnprocessable();
        $setup = $this->postJson('/api/v1/security/two-factor/setup', ['current_password' => self::PASSWORD])->assertOk()->json();
        $this->assertNull($user->fresh()->two_factor_secret);
        $this->assertNotSame($setup['secret'], $user->fresh()->getRawOriginal('two_factor_pending_secret'));
        $this->assertStringContainsString('secret='.$setup['secret'], $setup['otpauth_uri']);
        $code = app(Totp::class)->code($setup['secret'], now()->getTimestamp());

        $confirmed = $this->postJson('/api/v1/security/two-factor/confirm', ['code' => $code])->assertOk()->assertJsonPath('two_factor_enabled', true)->json();

        $this->assertCount(10, $confirmed['recovery_codes']);
        $this->assertSame(1, $user->fresh()->auth_version);
        $this->assertNotSame($setup['secret'], $user->fresh()->getRawOriginal('two_factor_secret'));
        $this->assertNull($user->fresh()->two_factor_pending_secret);
        $this->assertSame(hash('sha256', $confirmed['recovery_codes'][0]), $user->fresh()->two_factor_recovery_codes[0]);
        $this->getJson('/api/v1/security')->assertOk()->assertJsonPath('recovery_codes_remaining', 10)->assertJsonMissingPath('recovery_codes')->assertJsonMissingPath('secret');
        $this->postJson('/api/v1/security/two-factor/confirm', ['code' => $code])->assertConflict();
    }

    public function test_enrollment_is_bound_to_the_starting_session_and_expires(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $this->actingAs($user);
        $setup = $this->postJson('/api/v1/security/two-factor/setup', ['current_password' => self::PASSWORD])->assertOk()->json();
        $this->withSession(['security.enrollment' => ['nonce' => 'another_session', 'auth_version' => 0]])
            ->postJson('/api/v1/security/two-factor/confirm', ['code' => app(Totp::class)->code($setup['secret'], now()->getTimestamp())])->assertConflict();
        $setup = $this->postJson('/api/v1/security/two-factor/setup', ['current_password' => self::PASSWORD])->assertOk()->json();
        $this->travel(601)->seconds();
        $this->postJson('/api/v1/security/two-factor/confirm', ['code' => app(Totp::class)->code($setup['secret'], now()->getTimestamp())])->assertConflict();
        $this->assertNull($user->fresh()->two_factor_secret);
    }

    public function test_recovery_regeneration_and_disabling_require_password_and_current_factor(): void
    {
        $user = $this->enabledUser();
        $this->actingAs($user)->withSession(['auth.version' => 1]);
        $this->deleteJson('/api/v1/security/two-factor', ['current_password' => 'wrong', 'code' => $this->code()])->assertUnprocessable();
        $codes = $this->postJson('/api/v1/security/two-factor/recovery-codes', ['current_password' => self::PASSWORD, 'recovery_code' => self::RECOVERY])->assertOk()->json('recovery_codes');
        $this->assertCount(10, $codes);
        $this->assertSame(2, $user->fresh()->auth_version);
        $this->assertNotContains(hash('sha256', self::RECOVERY), $user->fresh()->two_factor_recovery_codes);

        $this->deleteJson('/api/v1/security/two-factor', ['current_password' => self::PASSWORD, 'recovery_code' => $codes[0]])->assertOk()->assertJsonPath('two_factor_enabled', false);

        $this->assertNull($user->fresh()->two_factor_secret);
        $this->assertNull($user->fresh()->two_factor_recovery_codes);
        $this->assertSame(3, $user->fresh()->auth_version);
        $this->getJson('/api/v1/security')->assertOk()->assertJsonPath('two_factor_enabled', false);
    }

    public function test_old_session_is_rejected_after_version_change_but_legacy_zero_version_is_adopted(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->getJson('/api/v1/security')->assertOk();
        $this->assertSame(0, session('auth.version'));
        User::whereKey($user->id)->update(['auth_version' => 1]);
        Auth::setUser($user->fresh());

        $this->getJson('/api/v1/security')->assertUnauthorized();

        $this->assertGuest();
        $this->actingAs($user->fresh())->withSession(['auth.version' => null]);
        $this->getJson('/api/v1/security')->assertUnauthorized();
    }

    public function test_registration_cannot_set_mfa_secrets_or_authentication_version(): void
    {
        Notification::fake();
        $this->postJson('/api/v1/register', ['name' => 'Secure User', 'email' => 'secure@example.test', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
            'auth_version' => 999, 'two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()->toIso8601String()])->assertCreated()->assertJsonMissingPath('user.auth_version');
        $user = User::where('email', 'secure@example.test')->sole();
        $this->assertSame(0, $user->auth_version);
        $this->assertNull($user->two_factor_secret);
        Notification::assertSentTo($user, VerifyAccountEmail::class);
    }

    public function test_security_endpoints_require_a_fully_authenticated_user(): void
    {
        $this->getJson('/api/v1/security')->assertUnauthorized();
        $this->postJson('/api/v1/security/two-factor/setup', ['current_password' => self::PASSWORD])->assertUnauthorized();
        $this->postJson('/api/v1/security/two-factor/confirm', ['code' => '123456'])->assertUnauthorized();
        $this->deleteJson('/api/v1/security/two-factor', ['current_password' => self::PASSWORD, 'code' => '123456'])->assertUnauthorized();
        $this->postJson('/api/v1/security/two-factor/recovery-codes', ['current_password' => self::PASSWORD, 'code' => '123456'])->assertUnauthorized();
    }

    public function test_password_change_between_validation_and_owner_lock_prevents_login(): void
    {
        $user = User::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        Event::listen(Validated::class, function (Validated $event) use ($user): void {
            if ($event->user->id === $user->id) {
                User::whereKey($user->id)->update(['password' => Hash::make('AnotherStrongPassword456!'), 'auth_version' => 1]);
            }
        });

        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertUnprocessable();

        $this->assertGuest();
        $this->assertNull(session('security.two_factor'));
    }
}
