<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\TerminalLink;
use App\Models\User;
use App\Notifications\VerifyAccountEmail;
use App\Services\Billing\PaymentManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function link(User $user): string
    {
        $url = (new VerifyAccountEmail)->verificationUrl($user);

        return parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
    }

    public function test_guest_is_sent_to_the_login_view_without_verifying_the_address(): void
    {
        $user = User::factory()->unverified()->create();
        $link = $this->link($user);

        $this->get($link)->assertRedirect('/?'.http_build_query(['verify_email' => $link], '', '&', PHP_QUERY_RFC3986));

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $this->getJson($link)->assertUnauthorized();
    }

    public function test_only_the_recipient_can_verify_and_a_replay_does_not_duplicate_audit(): void
    {
        $user = User::factory()->unverified()->create();
        $other = User::factory()->unverified()->create();
        $link = $this->link($user);
        $this->actingAs($other)->getJson($link)->assertForbidden();
        $this->actingAs($user)->getJson($link)->assertOk()->assertJsonPath('verified', true);
        $this->getJson($link)->assertOk();

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertSame(1, AuditEntry::where('action', 'security.email_verified')->where('user_id', $user->id)->count());
    }

    public function test_tampering_expiry_and_an_old_email_hash_never_verify_an_address(): void
    {
        $this->freezeTime();
        $user = User::factory()->unverified()->create();
        $this->actingAs($user);
        $link = $this->link($user);
        $this->getJson($link.'&admin=1')->assertForbidden();
        $wrongHash = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1('previous@example.test')], absolute: false);
        $this->getJson($wrongHash)->assertForbidden();
        $this->travel(61)->minutes();

        $this->getJson($link)->assertForbidden();

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_unverified_users_keep_read_pause_revocation_and_cancellation_access_but_not_new_connections(): void
    {
        $user = User::factory()->unverified()->create();
        $link = TerminalLink::factory()->create(['user_id' => $user->id]);
        $this->actingAs($user);
        $this->getJson('/api/v1/security')->assertOk()->assertJsonPath('email_verified', false);
        $this->getJson('/api/v1/billing')->assertOk();
        $this->postJson('/api/v1/security/two-factor/setup', [])->assertForbidden()->assertJsonPath('code', 'email_unverified');
        $this->postJson('/api/v1/security/two-factor/confirm', [])->assertForbidden()->assertJsonPath('code', 'email_unverified');
        $this->postJson('/api/v1/terminals', [])->assertForbidden()->assertJsonPath('code', 'email_unverified');
        $this->postJson('/api/v1/terminals/'.$link->id.'/rotate')->assertForbidden();
        $this->get('/api/v1/ctrader/connect')->assertRedirect('/?security=verify');
        $this->postJson('/api/v1/billing/checkout', [])->assertForbidden();
        $this->putJson('/api/v1/copy-pause', ['paused' => true])->assertOk();
        $this->deleteJson('/api/v1/terminals/'.$link->id)->assertNoContent();
        $this->mock(PaymentManager::class)->shouldReceive('cancel')->once()->with($user->id);
        $this->postJson('/api/v1/billing/subscription/cancel')->assertOk();
    }

    public function test_verification_resend_is_throttled_and_already_verified_users_do_not_receive_more_mail(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();
        $this->actingAs($user);
        for ($number = 0; $number < 6; $number++) {
            $this->postJson('/api/v1/email/verification-notification')->assertAccepted();
        }
        $this->postJson('/api/v1/email/verification-notification')->assertTooManyRequests();
        Notification::assertSentToTimes($user, VerifyAccountEmail::class, 6);
        $verified = User::factory()->create();
        $this->actingAs($verified)->withSession(['auth.version' => 0])->postJson('/api/v1/email/verification-notification')->assertAccepted();
        Notification::assertNotSentTo($verified, VerifyAccountEmail::class);
    }

    public function test_verification_mail_uses_a_separate_encrypted_queue_and_the_configured_origin(): void
    {
        config(['app.url' => 'https://duplikat.example', 'mail.default' => 'array']);
        $user = User::factory()->unverified()->create();
        $notification = new VerifyAccountEmail;
        $this->assertStringStartsWith('https://duplikat.example/email/verify/', $notification->verificationUrl($user));
        $user->sendEmailVerificationNotification();
        $job = DB::table('jobs')->sole();
        $this->assertSame('notifications', $job->queue);
        $payload = json_decode($job->payload, true, flags: JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(VerifyAccountEmail::class, $payload['data']['command']);

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'notifications', '--once' => true])->assertSuccessful();

        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('https://duplikat.example/email/verify/', $messages->first()->getOriginalMessage()->getHtmlBody());
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_registration_queues_verification_and_cannot_self_verify_or_enable_mfa(): void
    {
        Notification::fake();
        $this->postJson('/api/v1/register', ['name' => 'New customer', 'email' => 'new@example.test', 'password' => 'NewPassword12345!',
            'password_confirmation' => 'NewPassword12345!', 'email_verified_at' => now()->toIso8601String(), 'auth_version' => 10,
            'two_factor_secret' => 'ATTACKER', 'two_factor_confirmed_at' => now()->toIso8601String()])->assertCreated();
        $user = User::where('email', 'new@example.test')->sole();
        $this->assertFalse($user->hasVerifiedEmail());
        $this->assertSame(0, $user->auth_version);
        $this->assertNull($user->two_factor_secret);
        Notification::assertSentTo($user, VerifyAccountEmail::class);
    }

    public function test_auth_pages_do_not_leak_security_links_through_cache_or_referrer_headers(): void
    {
        $this->withoutVite();
        $this->get('/?reset_token=private-token&email=owner@example.test')->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Cache-Control', 'no-store, private');
    }
}
