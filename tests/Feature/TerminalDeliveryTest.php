<?php

namespace Tests\Feature;

use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TerminalDeliveryTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{TerminalLink, string} */
    private function terminalSession(?User $owner = null): array
    {
        $token = 'dt_'.bin2hex(random_bytes(32));
        $link = TerminalLink::factory()->online()->create(['user_id' => $owner?->id ?? User::factory(), 'token_hash' => hash('sha256', $token), 'session_id' => 'session_'.bin2hex(random_bytes(16))]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $link->id]);

        return [$link, $token];
    }

    public function test_session_and_claim_require_terminal_credentials_and_validate_session(): void
    {
        [$link, $token] = $this->terminalSession();
        foreach (['session', 'claim'] as $endpoint) {
            $this->withToken('invalid')->postJson('/api/terminal/v1/'.$endpoint, ['session_id' => $link->session_id])->assertUnauthorized();
            $this->withToken($token)->postJson('/api/terminal/v1/'.$endpoint, [])->assertUnprocessable()->assertJsonValidationErrors('session_id');
            $this->withToken($token)->postJson('/api/terminal/v1/'.$endpoint, ['session_id' => 'other_session_123'])->assertConflict();
        }
    }

    public function test_stream_metadata_is_scoped_to_credential_owner_and_cannot_switch_tenant(): void
    {
        $owner = User::factory()->create();
        [$first, $firstToken] = $this->terminalSession($owner);
        [$second, $secondToken] = $this->terminalSession($owner);
        [$foreign, $foreignToken] = $this->terminalSession();
        $firstResponse = $this->withToken($firstToken)->postJson('/api/terminal/v1/session', ['session_id' => $first->session_id])->assertOk()->assertHeader('X-Duplikat-Link', (string) $first->id)->assertHeader('Cache-Control', 'no-store, private');
        $sameOwner = $this->withToken($secondToken)->postJson('/api/terminal/v1/session', ['session_id' => $second->session_id])->assertOk();
        $otherOwner = $this->withToken($foreignToken)->postJson('/api/terminal/v1/session', ['session_id' => $foreign->session_id])->assertOk();

        $this->assertSame($firstResponse->headers->get('X-Duplikat-Scope'), $sameOwner->headers->get('X-Duplikat-Scope'));
        $this->assertNotSame($firstResponse->headers->get('X-Duplikat-Scope'), $otherOwner->headers->get('X-Duplikat-Scope'));
        $this->withToken($firstToken)->postJson('/api/terminal/v1/claim', ['session_id' => $foreign->session_id, 'user_id' => $foreign->user_id, 'terminal_link_id' => $foreign->id])->assertConflict();
        $this->assertSame('', $firstResponse->getContent());
    }

    public function test_stream_auth_does_not_extend_lease_and_revoked_token_is_rejected(): void
    {
        $this->freezeTime();
        [$link, $token] = $this->terminalSession();
        $expires = $link->lease_expires_at;
        $this->travel(10)->seconds();
        $this->withToken($token)->postJson('/api/terminal/v1/session', ['session_id' => $link->session_id])->assertOk();
        $this->assertTrue($link->fresh()->lease_expires_at->equalTo($expires));
        $this->travel(6)->seconds();
        $this->withToken($token)->postJson('/api/terminal/v1/session', ['session_id' => $link->session_id])->assertConflict();
        $this->withToken($token)->postJson('/api/terminal/v1/claim', ['session_id' => $link->session_id])->assertConflict();
        $link->update(['status' => 'revoked']);
        $this->withToken($token)->postJson('/api/terminal/v1/session', ['session_id' => $link->session_id])->assertUnauthorized()->assertHeaderMissing('X-Duplikat-Scope');
    }
}
