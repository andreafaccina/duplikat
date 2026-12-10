<?php

namespace Tests\Feature;

use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\CTraderCommand;
use App\Models\CTraderConnection;
use App\Models\CTraderCopy;
use App\Models\TerminalCommand;
use App\Models\TerminalCopy;
use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Models\TradeEvent;
use App\Models\TradingAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SetupGuideTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_guide_requires_a_current_authenticated_session(): void
    {
        $this->getJson('/api/v1/setup-guide')->assertUnauthorized();
        $owner = User::factory()->unverified()->create();
        $this->actingAs($owner)->withSession(['auth.version' => 0])->getJson('/api/v1/setup-guide')->assertOk();
        $owner->forceFill(['auth_version' => 1])->save();

        $this->actingAs($owner->fresh())->getJson('/api/v1/setup-guide')->assertUnauthorized();
    }

    public function test_an_empty_workspace_defaults_to_paper_without_counting_optional_security_steps(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-06T12:00:00+02:00'));
        $owner = User::factory()->unverified()->create();
        $foreign = TerminalCommand::factory()->create(['status' => 'filled']);

        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide?user_id='.$foreign->user_id)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('generated_at', '2026-12-06T10:00:00+00:00')
            ->assertJsonPath('source', 'paper')->assertJsonPath('progress', ['completed' => 0, 'total' => 4, 'state' => 'not_started']);

        $steps = $this->steps($response);
        $this->assertSame(['email_verified', 'two_factor', 'account_pair', 'enabled_rule', 'copying_enabled', 'first_copy'], array_keys($steps));
        $this->assertFalse($steps['email_verified']['required']);
        $this->assertFalse($steps['two_factor']['required']);
        $this->assertSame('pending', $steps['account_pair']['status']);
        $this->assertSame('pending', $steps['first_copy']['status']);
    }

    #[DataProvider('invalidSources')]
    public function test_unavailable_or_malformed_sources_return_422(mixed $source): void
    {
        $this->actingAs(User::factory()->create());

        $this->getJson('/api/v1/setup-guide?'.http_build_query(['source' => $source]))->assertUnprocessable()->assertJsonValidationErrors('source');
    }

    public static function invalidSources(): array
    {
        return [['live'], ['PAPER'], [''], [['paper']]];
    }

    #[DataProvider('sources')]
    public function test_a_coherent_configured_path_in_each_source_is_complete_even_with_optional_mfa_pending(string $source, int $total): void
    {
        $this->freezeTime();
        [$owner] = $this->scenario($source);

        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide?source='.$source)->assertOk()
            ->assertJsonPath('progress', ['completed' => $total, 'total' => $total, 'state' => 'configured']);

        $steps = $this->steps($response);
        $this->assertSame('pending', $steps['two_factor']['status']);
        $this->assertSame('complete', $steps['account_pair']['status']);
        $this->assertSame('complete', $steps['first_copy']['status']);
        $this->assertSame($source !== 'paper', $steps['email_verified']['required']);
    }

    public static function sources(): array
    {
        return [['paper', 4], ['terminals', 6], ['ctrader', 6]];
    }

    public function test_email_is_required_for_demo_and_mfa_only_completes_after_both_confirmation_and_a_secret_exist(): void
    {
        $this->freezeTime();
        [$owner] = $this->scenario('terminals');
        $owner->forceFill(['email_verified_at' => null, 'two_factor_secret' => 'PRIVATE_PENDING_FACTOR', 'two_factor_confirmed_at' => null])->save();
        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide?source=terminals')->assertOk()->assertJsonPath('progress.completed', 5);
        $this->assertSame('pending', $this->steps($response)['email_verified']['status']);
        $this->assertSame('pending', $this->steps($response)['two_factor']['status']);
        $owner->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => now()])->save();
        $response = $this->getJson('/api/v1/setup-guide?source=terminals')->assertOk();
        $this->assertSame('pending', $this->steps($response)['two_factor']['status']);
        $owner->forceFill(['two_factor_secret' => 'PRIVATE_CONFIRMED_FACTOR', 'email_verified_at' => now()])->save();

        $response = $this->getJson('/api/v1/setup-guide?source=terminals')->assertOk()->assertJsonPath('progress.state', 'configured');

        $this->assertSame('complete', $this->steps($response)['two_factor']['status']);
    }

    #[DataProvider('sources')]
    public function test_only_confirmed_openings_complete_the_historical_copy_step(string $source, int $unused): void
    {
        [$owner, $rule, $record] = $this->scenario($source);
        $subject = $source === 'paper' ? TradeEvent::findOrFail($record->trade_event_id) : $record;
        $subject->update(['kind' => 'close']);
        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide?source='.$source)->assertOk();
        $this->assertSame('pending', $this->steps($response)['first_copy']['status']);
        $subject->update(['kind' => 'open']);
        $record->update(['status' => $source === 'paper' ? 'pending' : ($source === 'terminals' ? 'queued' : 'accepted')]);

        $response = $this->getJson('/api/v1/setup-guide?source='.$source)->assertOk();

        $this->assertSame('pending', $this->steps($response)['first_copy']['status']);
    }

    #[DataProvider('demoSources')]
    public function test_two_compatible_demo_accounts_before_creating_a_rule_have_a_connected_pair_without_array_key_gaps(string $source): void
    {
        $this->freezeTime();
        [$owner, $rule, $record] = $this->scenario($source);
        $record->delete();
        if ($source === 'terminals') {
            DB::table('terminal_copies')->where('copy_rule_id', $rule->id)->delete();
        } else {
            DB::table('ctrader_copies')->where('copy_rule_id', $rule->id)->delete();
        }
        $rule->delete();

        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide?source='.$source)->assertOk();

        $steps = $this->steps($response);
        $this->assertSame('complete', $steps['connection']['status']);
        $this->assertSame('complete', $steps['account_pair']['status']);
        $this->assertSame('pending', $steps['enabled_rule']['status']);
        $this->assertSame('setup_incomplete', $steps['copying_enabled']['detail_code']);
    }

    public static function demoSources(): array
    {
        return [['terminals'], ['ctrader']];
    }

    #[DataProvider('pauseStates')]
    public function test_pause_and_account_state_are_current_while_first_confirmation_remains_historical(array $flags, bool $pauseAccount, string $reason): void
    {
        $this->freezeTime();
        [$owner, $rule] = $this->scenario('paper');
        $owner->forceFill($flags)->save();
        if ($pauseAccount) {
            TradingAccount::whereKey($rule->follower_account_id)->update(['status' => 'paused']);
        }

        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide')->assertOk();

        $steps = $this->steps($response);
        $this->assertSame('attention', $steps['copying_enabled']['status']);
        $this->assertSame($reason, $steps['copying_enabled']['detail_code']);
        $this->assertSame('complete', $steps['first_copy']['status']);
        $response->assertJsonPath('progress.completed', 3)->assertJsonPath('progress.state', 'in_progress');
    }

    public static function pauseStates(): array
    {
        return [[['copy_paused' => true], false, 'global_pause'], [['copy_paused' => true, 'admin_copy_paused' => true], false, 'admin_copy_pause'], [[], true, 'account_paused']];
    }

    public function test_a_disabled_rule_and_fake_paper_import_do_not_satisfy_the_configuration(): void
    {
        [$owner, $rule] = $this->scenario('paper');
        $rule->update(['enabled' => false]);
        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide')->assertOk();
        $this->assertSame('pending', $this->steps($response)['enabled_rule']['status']);
        $this->assertSame('complete', $this->steps($response)['first_copy']['status']);
        TradingAccount::whereKey($rule->master_account_id)->update(['broker_account_id' => 'imported-account']);

        $response = $this->getJson('/api/v1/setup-guide')->assertOk();

        $this->assertSame('pending', $this->steps($response)['account_pair']['status']);
        $this->assertSame('pending', $this->steps($response)['first_copy']['status']);
    }

    #[DataProvider('foreignParents')]
    public function test_foreign_or_incoherent_confirmation_parents_never_complete_the_historical_step(string $source, string $parent): void
    {
        [$owner, $rule, $record] = $this->scenario($source);
        $foreign = User::factory()->create();
        if ($parent === 'rule') {
            $rule->update(['user_id' => $foreign->id]);
        } elseif ($parent === 'master' || $parent === 'follower') {
            TradingAccount::whereKey($rule->{$parent.'_account_id'})->update(['user_id' => $foreign->id]);
        } elseif ($parent === 'event') {
            TradeEvent::whereKey($record->trade_event_id)->update(['user_id' => $foreign->id]);
        } elseif ($parent === 'connection') {
            $record->update(['ctrader_connection_id' => CTraderConnection::factory()->create()->id]);
        } elseif ($parent === 'link') {
            $record->update(['terminal_link_id' => TerminalLink::factory()->online()->create()->id]);
        }

        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide?source='.$source)->assertOk();

        $this->assertSame('pending', $this->steps($response)['first_copy']['status']);
    }

    public static function foreignParents(): array
    {
        return [['paper', 'rule'], ['paper', 'event'], ['paper', 'follower'], ['terminals', 'master'], ['terminals', 'link'], ['ctrader', 'connection'], ['ctrader', 'follower']];
    }

    #[DataProvider('unhealthyTerminalStates')]
    public function test_terminal_heartbeat_lease_and_snapshot_health_are_required_for_the_entire_selected_pair(string $change): void
    {
        $this->freezeTime();
        [$owner, $rule] = $this->scenario('terminals');
        $link = TerminalLink::where('trading_account_id', $rule->follower_account_id)->firstOrFail();
        match ($change) {
            'heartbeat_old' => $link->update(['last_seen_at' => now()->subSeconds(31)]),
            'heartbeat_future' => $link->update(['last_seen_at' => now()->addSecond()]),
            'lease_deadline' => $link->update(['lease_expires_at' => now()]),
            'missing_snapshot' => $link->snapshot->delete(),
            'continuity_lost' => $link->snapshot->update(['continuity_ok' => false]),
            'snapshot_old' => $link->snapshot->update(['observed_at' => now()->subSeconds(31)]),
            'snapshot_future' => $link->snapshot->update(['observed_at' => now()->addSecond()]),
            'broker_disconnected' => $link->snapshot->update(['account_state' => ['connected' => false, 'trade_allowed' => true]]),
            'trading_disabled' => $link->snapshot->update(['account_state' => ['connected' => true, 'trade_allowed' => false]]),
        };

        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide?source=terminals')->assertOk();

        $this->assertSame('attention', $this->steps($response)['connection']['status']);
        $this->assertSame('connection_unavailable', $this->steps($response)['connection']['detail_code']);
        $response->assertJsonPath('progress.state', 'in_progress');
    }

    public static function unhealthyTerminalStates(): array
    {
        return array_map(fn (string $change): array => [$change], ['heartbeat_old', 'heartbeat_future', 'lease_deadline', 'missing_snapshot', 'continuity_lost', 'snapshot_old', 'snapshot_future', 'broker_disconnected', 'trading_disabled']);
    }

    public function test_terminal_freshness_includes_thirty_seconds_and_unrelated_online_links_do_not_mask_an_offline_rule(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-06T10:00:00Z'));
        [$owner, $rule] = $this->scenario('terminals');
        $link = TerminalLink::where('trading_account_id', $rule->follower_account_id)->firstOrFail();
        $link->update(['last_seen_at' => now()->subSeconds(30), 'lease_expires_at' => now()->addSecond()]);
        $link->snapshot->update(['observed_at' => now()->subSeconds(30)]);
        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide?source=terminals')->assertOk();
        $this->assertSame('complete', $this->steps($response)['connection']['status']);
        foreach (range(1, 2) as $unused) {
            $extra = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
            TerminalSnapshot::factory()->create(['terminal_link_id' => $extra->id]);
        }
        $link->update(['last_seen_at' => now()->subSeconds(31)]);

        $response = $this->getJson('/api/v1/setup-guide?source=terminals')->assertOk();

        $this->assertSame('attention', $this->steps($response)['connection']['status']);
    }

    public function test_revoked_terminal_bindings_and_mismatched_demo_authorizations_do_not_make_a_valid_pair(): void
    {
        [$owner, $rule] = $this->scenario('terminals');
        TerminalLink::where('trading_account_id', $rule->follower_account_id)->update(['status' => 'revoked']);
        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide?source=terminals')->assertOk();
        $this->assertSame('pending', $this->steps($response)['account_pair']['status']);
        $this->assertSame('complete', $this->steps($response)['first_copy']['status']);
        [$ctraderOwner, $ctraderRule] = $this->scenario('ctrader');
        TradingAccount::whereKey($ctraderRule->follower_account_id)->update(['ctrader_connection_id' => CTraderConnection::factory()->create()->id]);

        $response = $this->actingAs($ctraderOwner)->withSession(['auth.version' => 0])->getJson('/api/v1/setup-guide?source=ctrader')->assertOk();

        $this->assertSame('pending', $this->steps($response)['account_pair']['status']);
        $this->assertSame('pending', $this->steps($response)['first_copy']['status']);
    }

    #[DataProvider('ctraderChanges')]
    public function test_ctrader_requires_a_current_local_worker_and_authorization_while_preserving_past_confirmation(string $change): void
    {
        $this->freezeTime();
        [$owner, $rule] = $this->scenario('ctrader');
        $connection = CTraderConnection::findOrFail(TradingAccount::findOrFail($rule->master_account_id)->ctrader_connection_id);
        match ($change) {
            'heartbeat_future' => $connection->update(['last_heartbeat_at' => now()->addSecond()]),
            'heartbeat_old' => $connection->update(['last_heartbeat_at' => now()->subSeconds(31)]),
            'lease_deadline' => $connection->update(['lease_expires_at' => now()]),
            'access_expired' => $connection->update(['expires_at' => now()]),
            'error' => $connection->update(['status' => 'error']),
            'revoked' => $connection->update(['status' => 'revoked']),
            'credentials_cleared' => $connection->update(['access_token' => null, 'refresh_token' => null]),
        };

        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide?source=ctrader')->assertOk();

        $steps = $this->steps($response);
        $this->assertSame(in_array($change, ['revoked', 'credentials_cleared'], true) ? 'pending' : 'attention', $steps['connection']['status']);
        $this->assertSame('complete', $steps['first_copy']['status']);
        $response->assertJsonPath('progress.state', 'in_progress');
    }

    public static function ctraderChanges(): array
    {
        return array_map(fn (string $change): array => [$change], ['heartbeat_future', 'heartbeat_old', 'lease_deadline', 'access_expired', 'error', 'revoked', 'credentials_cleared']);
    }

    public function test_the_guide_reads_bounded_facts_without_mutations_network_messages_or_secrets(): void
    {
        $this->freezeTime();
        [$owner] = $this->scenario('terminals');
        $this->scenario('terminals', $owner);
        $owner->forceFill(['two_factor_secret' => 'PRIVATE_MFA_SECRET', 'two_factor_confirmed_at' => now()])->save();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide?source=terminals')->assertOk();

        $this->assertSame(['generated_at', 'source', 'environment', 'progress', 'steps'], array_keys($response->json()));
        foreach ($response->json('steps') as $step) {
            $this->assertContains($step['action'], ['security', 'accounts', 'terminals', 'ctrader', 'rules', 'activity', 'monitoring', 'cockpit']);
            $this->assertSame($step['status'] === 'complete' ? ['key', 'status', 'required', 'action'] : ['key', 'status', 'required', 'action', 'detail_code'], array_keys($step));
        }
        $this->assertSame('complete', $this->steps($response)['two_factor']['status']);
        foreach (['PRIVATE_MFA_SECRET', 'PRIVATE_ACCOUNT', 'PRIVATE_PAYLOAD', 'PRIVATE_TOKEN', 'login', 'password', 'secret', 'lease_owner', 'account_state', 'user_id'] as $private) {
            $response->assertDontSee($private);
        }
        $this->assertLessThanOrEqual(8, count($queries));
        foreach ($queries as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|create|drop|alter|replace|truncate)\b/i', $query);
        }
        $this->assertDatabaseCount('audit_entries', 0);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    #[DataProvider('demoMasterRoles')]
    public function test_demo_paths_follow_the_follower_engine_and_accept_read_only_netting_masters(string $source, bool $cross, string $masterType): void
    {
        $this->freezeTime();
        [$owner, $rule] = $this->demoRoleScenario($source, $cross, $masterType);

        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide?source='.$source)->assertOk()
            ->assertJsonPath('source', $source)->assertJsonPath('progress', ['completed' => 6, 'total' => 6, 'state' => 'configured']);

        $steps = $this->steps($response);
        $this->assertSame('complete', $steps['connection']['status']);
        $this->assertSame('complete', $steps['first_copy']['status']);
        $other = $this->getJson('/api/v1/setup-guide?source='.($source === 'terminals' ? 'ctrader' : 'terminals'))->assertOk();
        $this->assertSame('pending', $this->steps($other)['first_copy']['status']);
        $this->assertSame($masterType, TradingAccount::findOrFail($rule->master_account_id)->account_type);
    }

    public static function demoMasterRoles(): array
    {
        return [
            'terminal master to cTrader' => ['ctrader', true, 'HEDGED'],
            'netted terminal master to cTrader' => ['ctrader', true, 'NETTED'],
            'cTrader master to terminal' => ['terminals', true, 'HEDGED'],
            'netted cTrader master to terminal' => ['terminals', true, 'NETTED'],
            'netted terminal master to terminal' => ['terminals', false, 'NETTED'],
            'netted cTrader master to cTrader' => ['ctrader', false, 'NETTED'],
        ];
    }

    public function test_cross_confirmation_requires_the_terminal_master_binding_identity(): void
    {
        [$owner, $rule] = $this->demoRoleScenario('ctrader', true, 'NETTED');
        TerminalLink::where('trading_account_id', $rule->master_account_id)->update(['server' => 'another-server']);

        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide?source=ctrader')->assertOk();

        $this->assertSame('pending', $this->steps($response)['first_copy']['status']);
    }

    public function test_cross_confirmation_requires_the_ctrader_master_authorization_owner(): void
    {
        [$owner, $rule] = $this->demoRoleScenario('terminals', true, 'NETTED');
        $master = TradingAccount::findOrFail($rule->master_account_id);
        CTraderConnection::whereKey($master->ctrader_connection_id)->update(['user_id' => User::factory()->create()->id]);

        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide?source=terminals')->assertOk();

        $this->assertSame('pending', $this->steps($response)['first_copy']['status']);
    }

    public function test_a_terminal_follower_path_points_to_the_offline_ctrader_master_without_losing_past_confirmation(): void
    {
        [$owner, $rule] = $this->demoRoleScenario('terminals', true, 'NETTED');
        $master = TradingAccount::findOrFail($rule->master_account_id);
        CTraderConnection::whereKey($master->ctrader_connection_id)->update(['lease_expires_at' => now()]);

        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide?source=terminals')->assertOk()->assertJsonPath('source', 'terminals');

        $steps = $this->steps($response);
        $this->assertSame('attention', $steps['connection']['status']);
        $this->assertSame('ctrader', $steps['connection']['action']);
        $this->assertSame('complete', $steps['first_copy']['status']);
    }

    public function test_a_netting_follower_is_not_counted_as_a_supported_demo_path_without_an_explicit_capability(): void
    {
        [$owner, $rule] = $this->demoRoleScenario('terminals', true, 'NETTED');
        TradingAccount::whereKey($rule->follower_account_id)->update(['account_type' => 'NETTED']);

        $response = $this->actingAs($owner)->getJson('/api/v1/setup-guide?source=terminals')->assertOk();

        $this->assertSame('pending', $this->steps($response)['enabled_rule']['status']);
        $this->assertSame('pending', $this->steps($response)['first_copy']['status']);
    }

    /** @return array{User, CopyRule, Model} */
    private function demoRoleScenario(string $source, bool $cross, string $masterType): array
    {
        [$owner, $rule, $record] = $this->scenario($source);
        if ($cross && $source === 'ctrader') {
            $link = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
            TerminalSnapshot::factory()->create(['terminal_link_id' => $link->id, 'account_state' => ['connected' => true, 'trade_allowed' => false, 'hedged' => $masterType === 'HEDGED']]);
            $rule->update(['master_account_id' => $link->trading_account_id]);
        } elseif ($cross) {
            $connection = CTraderConnection::factory()->create(['user_id' => $owner->id, 'last_heartbeat_at' => now(), 'lease_expires_at' => now()->addMinute()]);
            $master = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Cross master', 'platform' => 'ctrader', 'mode' => 'ctrader_demo', 'broker' => 'Demo',
                'login' => 'cross-master', 'ctrader_connection_id' => $connection->id, 'account_type' => $masterType]);
            $rule->update(['master_account_id' => $master->id]);
        }
        TradingAccount::whereKey($rule->master_account_id)->update(['account_type' => $masterType]);
        if (! $cross && $source === 'terminals') {
            $link = TerminalLink::where('trading_account_id', $rule->master_account_id)->firstOrFail();
            $link->snapshot->update(['account_state' => ['connected' => true, 'trade_allowed' => false, 'hedged' => false]]);
        }

        return [$owner, $rule, $record];
    }

    /** @return array{User, CopyRule, Model} */
    private function scenario(string $source, ?User $owner = null): array
    {
        $owner ??= User::factory()->create();
        if ($source === 'paper') {
            $accounts = [];
            foreach (['Master', 'Follower'] as $name) {
                $accounts[] = TradingAccount::create(['user_id' => $owner->id, 'name' => 'PRIVATE_ACCOUNT '.$name, 'platform' => 'paper', 'broker' => 'Paper', 'login' => (string) Str::uuid()]);
            }
            $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $accounts[0]->id, 'follower_account_id' => $accounts[1]->id, 'symbols' => ['EURUSD']]);
            $event = TradeEvent::create(['user_id' => $owner->id, 'master_account_id' => $accounts[0]->id, 'event_id' => (string) Str::uuid(), 'payload_hash' => hash('sha256', 'test'),
                'position_ref' => (string) Str::uuid(), 'kind' => 'open', 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000]);
            $record = CopyExecution::create(['user_id' => $owner->id, 'copy_rule_id' => $rule->id, 'trade_event_id' => $event->id, 'status' => 'simulated', 'volume_micros' => 100000]);
        } elseif ($source === 'terminals') {
            $record = TerminalCommand::factory()->create(['user_id' => $owner->id, 'status' => 'filled', 'payload' => ['PRIVATE_PAYLOAD' => 'PRIVATE_TOKEN'],
                'terminal_copy_id' => TerminalCopy::factory()->create(['user_id' => $owner->id])->id]);
            $rule = $record->copy->rule;
            foreach (TerminalLink::whereIn('trading_account_id', [$rule->master_account_id, $rule->follower_account_id])->get() as $link) {
                TerminalSnapshot::factory()->create(['terminal_link_id' => $link->id]);
            }
        } else {
            $record = CTraderCommand::factory()->create(['user_id' => $owner->id, 'status' => 'filled',
                'ctrader_copy_id' => CTraderCopy::factory()->create(['user_id' => $owner->id])->id]);
            $rule = $record->copy->rule;
            CTraderConnection::whereKey($record->ctrader_connection_id)->update(['last_heartbeat_at' => now(), 'lease_expires_at' => now()->addMinute()]);
        }

        return [$owner, $rule, $record];
    }

    /** @return array<string, array<string, mixed>> */
    private function steps(TestResponse $response): array
    {
        return array_column($response->json('steps'), null, 'key');
    }
}
