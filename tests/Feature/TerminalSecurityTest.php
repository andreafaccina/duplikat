<?php

namespace Tests\Feature;

use App\Models\CopyRule;
use App\Models\TerminalCommand;
use App\Models\TerminalCopy;
use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Models\TradingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TerminalSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_required_ea_helpers_are_authenticated_downloads_from_the_source_allowlist(): void
    {
        foreach (['risk', 'netting', 'events'] as $name) {
            $this->getJson('/api/v1/terminals/download/'.$name)->assertUnauthorized();
        }
        $this->actingAs(User::factory()->create());
        $this->get('/api/v1/terminals/download/risk')->assertOk()->assertDownload('DuplikatRisk.mqh');
        $this->get('/api/v1/terminals/download/netting')->assertOk()->assertDownload('DuplikatNetting.mqh');
        $this->get('/api/v1/terminals/download/events')->assertOk()->assertDownload('DuplikatEvents.mqh');
        $this->get('/api/v1/terminals/download/not-a-source')->assertNotFound();
    }

    /** @return array{0: TerminalLink, 1: string} */
    private function pair(User $owner, string $login = '12345'): array
    {
        $this->actingAs($owner);
        $response = $this->postJson('/api/v1/terminals', [
            'name' => 'Demo '.$login,
            'platform' => 'mt5',
            'login' => $login,
            'server' => 'Broker-Demo',
            'max_order_micros' => 1000000,
            'max_exposure_micros' => 5000000,
        ])->assertCreated();

        return [TerminalLink::findOrFail($response->json('link.id')), $response->json('agent_token')];
    }

    private function snapshot(TerminalLink $link, array $changes = []): array
    {
        return array_replace_recursive([
            'session_id' => 'native-agent-session-1',
            'sequence' => 1,
            'observed_at' => now()->getTimestampMs(),
            'account' => ['platform' => $link->platform, 'login' => $link->login, 'server' => $link->server, 'demo' => true, 'hedged' => true, 'connected' => true, 'trade_allowed' => true, 'currency' => 'EUR'],
            'symbols' => [['name' => 'EURUSD', 'min_lot_micros' => 10000, 'max_lot_micros' => 100000000, 'lot_step_micros' => 10000, 'contract_size' => '100000', 'digits' => 5]],
            'positions' => [],
            'receipts' => [],
            'continuity_ok' => true,
        ], $changes);
    }

    private function position(array $changes = []): array
    {
        return array_replace([
            'position_ref' => 'master-position-1', 'ticket' => '50001', 'symbol' => 'EURUSD', 'side' => 'buy',
            'volume_micros' => 100000, 'opened_at' => now()->subSecond()->getTimestampMs(),
            'stop_loss' => '1.05000', 'take_profit' => '1.15000', 'magic' => 0, 'comment' => '',
        ], $changes);
    }

    private function commandFor(TerminalLink $follower): TerminalCommand
    {
        $master = TradingAccount::create([
            'user_id' => $follower->user_id, 'name' => 'Source fixture', 'platform' => 'mt4', 'mode' => 'terminal_demo',
            'login' => '98765', 'broker' => 'Source-Demo', 'account_type' => 'HEDGED',
        ]);
        $rule = CopyRule::create([
            'user_id' => $follower->user_id, 'master_account_id' => $master->id, 'follower_account_id' => $follower->trading_account_id,
            'multiplier_bps' => 10000, 'symbols' => ['EURUSD'],
        ]);
        $copy = TerminalCopy::factory()->create([
            'user_id' => $follower->user_id, 'copy_rule_id' => $rule->id, 'source_position_ref' => 'source-1',
            'symbol' => 'EURUSD', 'side' => 'buy', 'source_initial_volume_micros' => 100000,
        ]);

        return TerminalCommand::factory()->create([
            'user_id' => $follower->user_id, 'terminal_link_id' => $follower->id, 'terminal_copy_id' => $copy->id,
            'command_id' => (string) Str::uuid(), 'kind' => 'open', 'status' => 'dispatched',
            'requested_volume_micros' => 100000, 'magic' => 1000000001,
            'payload' => ['symbol' => 'EURUSD', 'side' => 'buy', 'ticket' => '0', 'stop_loss' => '0', 'take_profit' => '0', 'magic' => 1000000001],
            'submitted_at' => now(), 'expires_at' => now()->addSeconds(10),
        ]);
    }

    public function test_session_and_agent_authentication_cannot_be_substituted_for_each_other(): void
    {
        $this->freezeTime();
        $this->getJson('/api/v1/terminals')->assertUnauthorized();
        [$link, $token] = $this->pair(User::factory()->create());

        $this->postJson('/api/terminal/v1/exchange', $this->snapshot($link))->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/terminals')->assertUnauthorized();
        $this->withToken('invalid-credential')->postJson('/api/terminal/v1/exchange', $this->snapshot($link))->assertUnauthorized();
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $this->snapshot($link))->assertOk()->assertContent("OK|1|\nNONE");

        $this->assertDatabaseHas('terminal_links', ['id' => $link->id, 'status' => 'online']);
    }

    public function test_pairing_exposes_token_once_stores_only_a_hash_and_never_returns_credentials_in_index(): void
    {
        $owner = User::factory()->create();
        [$link, $token] = $this->pair($owner);

        $this->assertMatchesRegularExpression('/^dt_[a-f0-9]{64}$/D', $token);
        $this->assertNotSame($token, $link->token_hash);
        $this->assertSame(64, strlen($link->token_hash));
        $this->assertSame('terminal_pending', $link->account->mode);
        $response = $this->getJson('/api/v1/terminals')->assertOk()->assertJsonCount(1, 'links')
            ->assertJsonMissingPath('agent_token')->assertJsonMissingPath('links.0.token_hash')
            ->assertJsonMissingPath('links.0.session_id')->assertJsonMissingPath('links.0.last_response')->assertDontSee($token);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_rotating_token_invalidates_the_old_token_and_requires_a_new_native_snapshot(): void
    {
        $this->freezeTime();
        [$link, $token] = $this->pair(User::factory()->create());
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $this->snapshot($link))->assertOk();

        $response = $this->postJson('/api/v1/terminals/'.$link->id.'/rotate')->assertOk()->assertJsonPath('link.account.mode', 'terminal_pending');
        $replacement = $response->json('agent_token');

        $this->assertNotSame($token, $replacement);
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $this->snapshot($link))->assertUnauthorized();
        $this->withToken($replacement)->postJson('/api/terminal/v1/exchange', $this->snapshot($link))->assertOk();
        $this->assertDatabaseHas('trading_accounts', ['id' => $link->trading_account_id, 'mode' => 'terminal_demo']);
        $this->assertDatabaseHas('audit_entries', ['user_id' => $link->user_id, 'action' => 'terminal.token_rotated']);
    }

    public function test_revocation_disables_agent_access_without_deleting_the_broker_account(): void
    {
        $this->freezeTime();
        [$link, $token] = $this->pair(User::factory()->create());
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $this->snapshot($link))->assertOk();

        $this->deleteJson('/api/v1/terminals/'.$link->id)->assertNoContent();

        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $this->snapshot($link))->assertUnauthorized();
        $this->assertDatabaseHas('terminal_links', ['id' => $link->id, 'status' => 'revoked']);
        $this->assertModelExists($link->account);
    }

    #[DataProvider('differentNativeIdentities')]
    public function test_snapshot_cannot_change_the_identity_bound_to_its_token(string $field, string $value): void
    {
        $this->freezeTime();
        [$link, $token] = $this->pair(User::factory()->create());

        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $this->snapshot($link, ['account' => [$field => $value]]))->assertForbidden();

        $this->assertDatabaseCount('terminal_snapshots', 0);
        $this->assertDatabaseHas('terminal_links', ['id' => $link->id, 'status' => 'waiting', 'last_sequence' => 0]);
    }

    public static function differentNativeIdentities(): array
    {
        return ['login' => ['login', '99999'], 'server' => ['server', 'OtherBroker-Demo'], 'platform' => ['platform', 'mt4']];
    }

    #[DataProvider('unsupportedAccountModes')]
    public function test_live_native_accounts_are_rejected_before_snapshot_is_persisted(string $field): void
    {
        $this->freezeTime();
        [$link, $token] = $this->pair(User::factory()->create());

        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $this->snapshot($link, ['account' => [$field => false]]))
            ->assertUnprocessable()->assertJsonValidationErrors('account.live_opt_in');

        $this->assertDatabaseCount('terminal_snapshots', 0);
        $this->assertDatabaseHas('trading_accounts', ['id' => $link->trading_account_id, 'mode' => 'terminal_pending']);
    }

    public static function unsupportedAccountModes(): array
    {
        return ['live account' => ['demo']];
    }

    public function test_netted_demo_can_publish_master_snapshots_without_becoming_a_hedged_account(): void
    {
        $this->freezeTime();
        [$link, $token] = $this->pair(User::factory()->create());
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $this->snapshot($link, ['account' => ['hedged' => false]]))->assertOk();
        $this->assertDatabaseHas('trading_accounts', ['id' => $link->trading_account_id, 'mode' => 'terminal_demo', 'account_type' => 'NETTED']);
        $this->assertDatabaseCount('terminal_commands', 0);
    }

    public function test_duplicate_agent_session_is_refused_until_the_first_lease_expires(): void
    {
        $this->freezeTime();
        [$link, $token] = $this->pair(User::factory()->create());
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $this->snapshot($link))->assertOk();

        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $this->snapshot($link, ['session_id' => 'second-agent-session']))->assertConflict();

        $this->assertSame('native-agent-session-1', $link->fresh()->session_id);
        $this->travel(16)->seconds();
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $this->snapshot($link, ['session_id' => 'second-agent-session']))->assertOk();
        $this->assertSame('second-agent-session', $link->fresh()->session_id);
    }

    public function test_snapshot_replay_returns_the_same_response_and_conflicting_replay_does_not_mutate_state(): void
    {
        $this->freezeTime();
        [$link, $token] = $this->pair(User::factory()->create());
        $snapshot = $this->snapshot($link);
        $first = $this->withToken($token)->postJson('/api/terminal/v1/exchange', $snapshot)->assertOk();

        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $snapshot)->assertOk()->assertContent($first->getContent());
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', array_replace_recursive($snapshot, ['account' => ['currency' => 'USD']]))->assertConflict();

        $this->assertDatabaseCount('terminal_snapshots', 1);
        $this->assertSame('EUR', TerminalSnapshot::where('terminal_link_id', $link->id)->firstOrFail()->account_state['currency']);
        $this->assertSame(1, $link->fresh()->last_sequence);
    }

    public function test_other_tenant_cannot_view_rotate_or_revoke_a_terminal_link(): void
    {
        [$link, $token] = $this->pair(User::factory()->create());
        $this->actingAs(User::factory()->create());

        $this->getJson('/api/v1/terminals')->assertOk()->assertJsonCount(0, 'links');
        $this->postJson('/api/v1/terminals/'.$link->id.'/rotate')->assertNotFound();
        $this->deleteJson('/api/v1/terminals/'.$link->id)->assertNotFound();

        $this->assertDatabaseHas('terminal_links', ['id' => $link->id, 'status' => 'waiting']);
        $this->assertSame(hash('sha256', $token), $link->fresh()->token_hash);
    }

    public function test_numeric_string_sequence_cannot_bypass_conflicting_replay_protection(): void
    {
        $this->freezeTime();
        [$link, $token] = $this->pair(User::factory()->create());
        $snapshot = $this->snapshot($link);
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $snapshot)->assertOk();

        $this->withToken($token)->postJson('/api/terminal/v1/exchange', array_replace_recursive($snapshot, ['sequence' => '1', 'account' => ['currency' => 'USD']]))->assertConflict();

        $this->assertSame(1, $link->fresh()->last_sequence);
        $this->assertSame('EUR', TerminalSnapshot::where('terminal_link_id', $link->id)->firstOrFail()->account_state['currency']);
        $this->assertDatabaseCount('terminal_snapshots', 1);
    }

    public function test_native_empty_comment_and_external_64_bit_magic_are_accepted_without_truncation(): void
    {
        $this->freezeTime();
        [$link, $token] = $this->pair(User::factory()->create());
        $snapshot = $this->snapshot($link, ['positions' => [$this->position(['comment' => '', 'magic' => '4294967296'])]]);

        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $snapshot)->assertOk()->assertContent("OK|1|\nNONE");

        $stored = TerminalSnapshot::where('terminal_link_id', $link->id)->firstOrFail()->positions[0];
        $this->assertSame('', (string) $stored['comment']);
        $this->assertSame('4294967296', (string) $stored['magic']);
        $this->assertDatabaseHas('terminal_links', ['id' => $link->id, 'status' => 'online']);
        $this->assertDatabaseCount('terminal_commands', 0);
    }

    public function test_agent_cannot_submit_a_receipt_for_a_different_accounts_command(): void
    {
        $this->freezeTime();
        [$ownerLink] = $this->pair(User::factory()->create());
        $command = $this->commandFor($ownerLink);
        [$attackerLink, $attackerToken] = $this->pair(User::factory()->create(), '67890');
        $snapshot = $this->snapshot($attackerLink, ['receipts' => [['command_id' => $command->command_id, 'status' => 'rejected', 'ticket' => null, 'volume_micros' => null, 'error_code' => 'FORGED_RECEIPT']]]);

        $this->withToken($attackerToken)->postJson('/api/terminal/v1/exchange', $snapshot)->assertNotFound();

        $this->assertDatabaseHas('terminal_commands', ['id' => $command->id, 'status' => 'dispatched', 'error_code' => null]);
        $this->assertDatabaseCount('terminal_snapshots', 0);
        $this->assertDatabaseHas('terminal_links', ['id' => $attackerLink->id, 'last_sequence' => 0]);
    }

    #[DataProvider('unsafePrices')]
    public function test_protocol_injection_in_a_protection_price_is_rejected(string $field, string $value): void
    {
        $this->freezeTime();
        [$link, $token] = $this->pair(User::factory()->create());
        $snapshot = $this->snapshot($link, ['positions' => [$this->position([$field => $value])]]);

        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $snapshot)->assertUnprocessable()->assertJsonValidationErrors('positions.0.'.$field);

        $this->assertDatabaseCount('terminal_snapshots', 0);
        $this->assertDatabaseCount('terminal_commands', 0);
    }

    public static function unsafePrices(): array
    {
        return ['pipe in stop loss' => ['stop_loss', '1.05000|COMMAND'], 'newline in take profit' => ['take_profit', "1.15000\nCOMMAND"]];
    }
}
