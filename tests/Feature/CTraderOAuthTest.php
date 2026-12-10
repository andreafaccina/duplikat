<?php

namespace Tests\Feature;

use App\Models\CTraderCommand;
use App\Models\CTraderConnection;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\CTraderOAuth;
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\DemoClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class CTraderOAuthTest extends TestCase
{
    public function test_live_oauth_callback_returns_to_the_live_configuration_tab(): void
    {
        $owner = User::factory()->create();
        $connection = CTraderConnection::factory()->create(['user_id' => $owner->id, 'environment' => 'live']);
        $this->mock(CTraderOAuth::class, function (MockInterface $mock) use ($connection): void {
            $mock->shouldReceive('complete')->once()->andReturn($connection);
        });
        $this->actingAs($owner)->get('/api/v1/ctrader/callback')->assertRedirect('/?ctrader=authorized&ctrader_environment=live');
    }

    public function test_live_history_status_and_revocation_remain_available_when_new_live_execution_is_disabled(): void
    {
        config(['trading.live_enabled' => false]);
        $owner = User::factory()->create();
        $connection = CTraderConnection::factory()->create(['user_id' => $owner->id, 'environment' => 'live']);
        $account = TradingAccount::create(['user_id' => $owner->id, 'platform' => 'ctrader', 'mode' => 'ctrader_live', 'ctrader_connection_id' => $connection->id,
            'name' => 'Live history', 'broker' => 'cTrader live', 'login' => '100', 'broker_account_id' => '100']);
        $other = CTraderConnection::factory()->create(['environment' => 'live']);

        $this->actingAs($owner)->getJson('/api/v1/ctrader/status?environment=live')->assertOk()
            ->assertJsonPath('live_enabled', false)->assertJsonPath('connection.id', $connection->id)
            ->assertJsonPath('accounts.0.id', $account->id)->assertJsonCount(1, 'accounts')
            ->assertJsonMissingPath('connection.access_token');
        $this->postJson('/api/v1/ctrader/sync', ['environment' => 'live'])->assertUnprocessable();
        $this->deleteJson('/api/v1/ctrader/connection', ['environment' => 'live'])->assertNoContent();
        $this->assertSame('revoked', $connection->fresh()->status);
        $this->assertNotSame('revoked', $other->fresh()->status);
    }

    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ctrader.client_id' => 'fake-app', 'ctrader.client_secret' => 'fake-client-secret', 'ctrader.redirect_uri' => 'https://duplikat.test/api/v1/ctrader/callback']);
    }

    public function test_endpoints_require_an_authenticated_session(): void
    {
        $this->getJson('/api/v1/ctrader/status')->assertUnauthorized();
        $this->getJson('/api/v1/ctrader/connect')->assertUnauthorized();
        $this->postJson('/api/v1/ctrader/sync')->assertUnauthorized();
        $this->deleteJson('/api/v1/ctrader/connection')->assertUnauthorized();
    }

    public function test_authorization_exchanges_a_session_bound_single_use_code_and_encrypts_tokens(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $this->actingAs($user);
        Http::preventStrayRequests();
        Http::fake(['https://openapi.ctrader.com/apps/token*' => Http::response(['accessToken' => 'private-access', 'refreshToken' => 'private-refresh', 'expiresIn' => 3600])]);

        $redirect = $this->get('/api/v1/ctrader/connect')->assertRedirect();
        $this->withCookie(config('session.cookie'), $this->app['session']->getId());
        parse_str(parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('trading', $query['scope']);
        $this->assertSame('https://duplikat.test/api/v1/ctrader/callback', $query['redirect_uri']);
        $this->get('/api/v1/ctrader/callback?'.http_build_query(['state' => $query['state'], 'code' => 'provider-code']))->assertRedirect('/?ctrader=authorized');

        $connection = CTraderConnection::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('private-access', $connection->access_token);
        $this->assertNotSame('private-access', DB::table('ctrader_connections')->where('id', $connection->id)->value('access_token'));
        $this->assertNotSame('private-refresh', DB::table('ctrader_connections')->where('id', $connection->id)->value('refresh_token'));
        $this->getJson('/api/v1/ctrader/status')->assertOk()->assertJsonMissingPath('connection.access_token')->assertJsonMissingPath('connection.refresh_token')->assertJsonMissingPath('connection.lease_owner');
        $this->get('/api/v1/ctrader/callback?'.http_build_query(['state' => $query['state'], 'code' => 'provider-code']))->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_callback_returns_403_for_invalid_or_expired_state_without_contacting_provider(): void
    {
        $this->freezeTime();
        $this->actingAs(User::factory()->create());
        Http::preventStrayRequests();
        $redirect = $this->get('/api/v1/ctrader/connect');
        parse_str(parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get('/api/v1/ctrader/callback?state=incorrect&code=malicious')->assertForbidden();
        $this->travel(11)->minutes();
        $this->get('/api/v1/ctrader/callback?'.http_build_query(['state' => $query['state'], 'code' => 'provider-code']))->assertForbidden();
        $this->assertDatabaseCount('ctrader_connections', 0);
        Http::assertNothingSent();
    }

    public function test_provider_errors_do_not_expose_tokens_codes_or_client_secret(): void
    {
        $this->actingAs(User::factory()->create());
        Http::preventStrayRequests();
        Http::fake(['https://openapi.ctrader.com/apps/token*' => Http::response(['errorCode' => 'INVALID_TOKEN', 'description' => 'fake-client-secret provider-code private-access'], 400)]);
        $redirect = $this->get('/api/v1/ctrader/connect');
        $this->withCookie(config('session.cookie'), $this->app['session']->getId());
        parse_str(parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $query);
        $response = $this->get('/api/v1/ctrader/callback?'.http_build_query(['state' => $query['state'], 'code' => 'provider-code']), ['Accept' => 'application/json']);
        $response->assertUnprocessable()->assertJsonValidationErrors('ctrader')->assertDontSee('fake-client-secret')->assertDontSee('provider-code')->assertDontSee('private-access');
        $this->assertDatabaseCount('ctrader_connections', 0);
        Http::assertSentCount(1);
    }

    public function test_refresh_rotates_credentials_once_and_reuses_fresh_token(): void
    {
        $this->freezeTime();
        $connection = CTraderConnection::factory()->expired()->create();
        Http::preventStrayRequests();
        Http::fake(['https://openapi.ctrader.com/apps/token*' => Http::response(['accessToken' => 'rotated-access', 'refreshToken' => 'rotated-refresh', 'expiresIn' => 7200])]);

        $this->assertSame('rotated-access', app(CTraderOAuth::class)->accessToken($connection));
        $this->assertSame('rotated-access', app(CTraderOAuth::class)->accessToken($connection));
        $this->assertSame('rotated-refresh', $connection->fresh()->refresh_token);
        Http::assertSent(fn (ClientRequest $request): bool => $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'fake-refresh-token');
        Http::assertSentCount(1);
    }

    public function test_sync_imports_only_authorized_hedged_demo_accounts_and_real_symbol_specifications(): void
    {
        $connection = CTraderConnection::factory()->create();
        $this->actingAs(User::findOrFail($connection->user_id));
        $client = $this->discoveryClient([['ctidTraderAccountId' => 100, 'isLive' => false], ['ctidTraderAccountId' => 999, 'isLive' => true]]);

        $this->postJson('/api/v1/ctrader/sync')->assertOk()->assertJsonPath('imported', 1)->assertJsonPath('skipped.0.reason', 'live_or_unverified_environment');
        $this->assertDatabaseHas('trading_accounts', ['broker_account_id' => '100', 'mode' => 'ctrader_demo', 'platform' => 'ctrader', 'currency' => 'USD', 'account_type' => 'HEDGED']);
        $this->assertDatabaseMissing('trading_accounts', ['broker_account_id' => '999']);
        $this->assertDatabaseHas('ctrader_symbols', ['broker_symbol_id' => '1', 'name' => 'EURUSD', 'lot_size' => 10000000, 'min_volume' => 100000, 'step_volume' => 100000, 'max_volume' => 1000000000]);
        $this->assertSame('connected', $connection->fresh()->status);
        $client->shouldHaveReceived('request')->with(2102, ['ctidTraderAccountId' => 100, 'accessToken' => 'fake-access-token'], 2103)->once();
    }

    public function test_sync_preserves_existing_account_status_and_risk_limits(): void
    {
        $connection = CTraderConnection::factory()->create();
        $this->actingAs(User::findOrFail($connection->user_id));
        $account = TradingAccount::create(['user_id' => $connection->user_id, 'ctrader_connection_id' => $connection->id, 'broker_account_id' => '100', 'name' => 'My configured follower', 'platform' => 'ctrader', 'mode' => 'ctrader_demo', 'broker' => 'cTrader demo', 'login' => '100', 'status' => 'paused', 'max_order_micros' => 200000, 'max_exposure_micros' => 300000]);
        $this->discoveryClient([['ctidTraderAccountId' => 100, 'isLive' => false]]);

        $this->postJson('/api/v1/ctrader/sync')->assertOk();

        $this->assertSame('paused', $account->fresh()->status);
        $this->assertSame(200000, $account->fresh()->max_order_micros);
        $this->assertSame('My configured follower', $account->fresh()->name);
        $this->assertDatabaseCount('trading_accounts', 1);
    }

    public function test_sync_does_not_open_another_connection_while_a_worker_owns_the_lease(): void
    {
        $this->freezeTime();
        $connection = CTraderConnection::factory()->create(['lease_owner' => '18f7f100-5484-47f3-97ad-1de2123e48bb', 'lease_expires_at' => now()->addMinutes(2)]);
        $this->actingAs(User::findOrFail($connection->user_id));
        $this->mock(DemoClientFactory::class)->shouldNotReceive('make');

        $this->postJson('/api/v1/ctrader/sync')->assertAccepted()->assertJsonPath('state', 'requested');

        $this->assertSame('18f7f100-5484-47f3-97ad-1de2123e48bb', $connection->fresh()->lease_owner);
        $this->assertDatabaseCount('trading_accounts', 0);
    }

    public function test_sync_rejects_view_only_tokens_without_importing_accounts(): void
    {
        $connection = CTraderConnection::factory()->create();
        $this->actingAs(User::findOrFail($connection->user_id));
        $this->discoveryClient([['ctidTraderAccountId' => 100, 'isLive' => false]], ['permissionScope' => 'SCOPE_VIEW']);

        $this->postJson('/api/v1/ctrader/sync')->assertUnprocessable()->assertJsonValidationErrors('ctrader');
        $this->assertDatabaseCount('trading_accounts', 0);
    }

    public function test_sync_imports_netted_accounts_for_master_use(): void
    {
        $connection = CTraderConnection::factory()->create();
        $this->actingAs(User::findOrFail($connection->user_id));
        $this->discoveryClient([['ctidTraderAccountId' => 100, 'isLive' => false]], [], ['accountType' => 'NETTED']);

        $this->postJson('/api/v1/ctrader/sync')->assertOk()->assertJsonPath('imported', 1);
        $this->assertDatabaseHas('trading_accounts', ['broker_account_id' => '100', 'account_type' => 'NETTED']);
        $this->assertDatabaseCount('ctrader_symbols', 1);
    }

    public function test_status_and_disconnect_cannot_reveal_or_modify_another_workspace(): void
    {
        $connection = CTraderConnection::factory()->create();
        $this->actingAs(User::factory()->create());

        $this->getJson('/api/v1/ctrader/status')->assertOk()->assertJsonPath('connection', null)->assertJsonCount(0, 'commands')->assertJsonCount(0, 'copies')->assertJsonCount(0, 'accounts');
        $this->postJson('/api/v1/ctrader/sync')->assertNotFound();
        $this->deleteJson('/api/v1/ctrader/connection')->assertNotFound();
        $this->assertSame('connected', $connection->fresh()->status);
    }

    public function test_disconnect_clears_tokens_and_pauses_demo_accounts_without_touching_paper_accounts(): void
    {
        $connection = CTraderConnection::factory()->create();
        $this->actingAs(User::findOrFail($connection->user_id));
        $demo = TradingAccount::create(['user_id' => $connection->user_id, 'ctrader_connection_id' => $connection->id, 'broker_account_id' => '100', 'name' => 'Demo', 'platform' => 'ctrader', 'mode' => 'ctrader_demo', 'broker' => 'cTrader demo', 'login' => '100']);
        $paper = TradingAccount::create(['user_id' => $connection->user_id, 'name' => 'Paper', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'paper-1']);

        $this->deleteJson('/api/v1/ctrader/connection')->assertNoContent();

        $this->assertNull($connection->fresh()->access_token);
        $this->assertNull($connection->fresh()->refresh_token);
        $this->assertSame('revoked', $connection->fresh()->status);
        $this->assertSame('paused', $demo->fresh()->status);
        $this->assertSame('active', $paper->fresh()->status);
        $this->assertDatabaseHas('audit_entries', ['user_id' => $connection->user_id, 'action' => 'ctrader.disconnected']);
    }

    public function test_an_account_cannot_be_imported_into_two_workspaces(): void
    {
        $original = CTraderConnection::factory()->create();
        TradingAccount::create(['user_id' => $original->user_id, 'ctrader_connection_id' => $original->id, 'broker_account_id' => '100', 'name' => 'Demo', 'platform' => 'ctrader', 'mode' => 'ctrader_demo', 'broker' => 'cTrader demo', 'login' => '100']);
        $other = CTraderConnection::factory()->create();
        $this->actingAs(User::findOrFail($other->user_id));
        $this->discoveryClient([['ctidTraderAccountId' => 100, 'isLive' => false]]);

        $this->postJson('/api/v1/ctrader/sync')->assertUnprocessable()->assertJsonValidationErrors('ctrader');

        $this->assertDatabaseCount('trading_accounts', 1);
        $this->assertDatabaseCount('ctrader_symbols', 0);
    }

    public function test_status_exposes_command_results_but_never_internal_payload(): void
    {
        $command = CTraderCommand::factory()->create();
        $this->actingAs(User::findOrFail($command->user_id));

        $this->getJson('/api/v1/ctrader/status')->assertOk()->assertJsonPath('commands.0.command_id', $command->command_id)->assertJsonMissingPath('commands.0.payload')->assertJsonMissingPath('connection.access_token')->assertJsonCount(1, 'copies');
    }

    public function test_rejected_close_can_request_reevaluation_without_sending_an_order(): void
    {
        $command = CTraderCommand::factory()->create(['kind' => 'close', 'status' => 'rejected', 'error_code' => 'MARKET_CLOSED']);
        $this->actingAs(User::findOrFail($command->user_id));

        $this->postJson('/api/v1/ctrader/commands/'.$command->id.'/retry')->assertAccepted()->assertJsonPath('status', 'retry_requested')->assertJsonMissingPath('payload');

        $this->assertSame('retry_requested', $command->fresh()->status);
        $this->assertDatabaseHas('audit_entries', ['user_id' => $command->user_id, 'action' => 'ctrader.retry_requested']);
        $this->assertDatabaseCount('ctrader_commands', 1);
    }

    public function test_unknown_outcome_and_rejected_open_cannot_be_retried(): void
    {
        $command = CTraderCommand::factory()->create(['kind' => 'close', 'status' => 'unknown']);
        $this->actingAs(User::findOrFail($command->user_id));

        $this->postJson('/api/v1/ctrader/commands/'.$command->id.'/retry')->assertUnprocessable()->assertJsonValidationErrors('command');
        $command->update(['kind' => 'open', 'status' => 'rejected']);
        $this->postJson('/api/v1/ctrader/commands/'.$command->id.'/retry')->assertUnprocessable()->assertJsonValidationErrors('command');

        $this->assertSame('rejected', $command->fresh()->status);
        $this->assertDatabaseMissing('audit_entries', ['action' => 'ctrader.retry_requested']);
    }

    public function test_retry_returns_404_for_a_command_owned_by_another_workspace(): void
    {
        $command = CTraderCommand::factory()->create(['kind' => 'close', 'status' => 'rejected']);
        $this->actingAs(User::factory()->create());

        $this->postJson('/api/v1/ctrader/commands/'.$command->id.'/retry')->assertNotFound();

        $this->assertSame('rejected', $command->fresh()->status);
    }

    private function discoveryClient(array $accounts, array $listOverrides = [], array $traderOverrides = []): MockInterface
    {
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('connect')->once();
        $client->shouldReceive('close')->once();
        $client->shouldReceive('request')->andReturnUsing(function (int $type, array $payload) use ($accounts, $listOverrides, $traderOverrides): array {
            return match ($type) {
                2149 => [...['permissionScope' => 'SCOPE_TRADE', 'ctidTraderAccount' => $accounts], ...$listOverrides],
                2102 => ['ctidTraderAccountId' => $payload['ctidTraderAccountId']],
                2121 => ['trader' => [...['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'accessRights' => 'FULL_ACCESS', 'accountType' => 'HEDGED', 'depositAssetId' => 2, 'traderLogin' => 12345], ...$traderOverrides]],
                2112 => ['asset' => [['assetId' => 2, 'name' => 'USD']]],
                2114 => ['symbol' => [['symbolId' => 1, 'symbolName' => 'EURUSD', 'enabled' => true]]],
                2116 => ['symbol' => [['symbolId' => 1, 'tradingMode' => 'ENABLED', 'lotSize' => 10000000, 'minVolume' => 100000, 'maxVolume' => 1000000000, 'stepVolume' => 100000]]],
                default => throw new \LogicException('Unexpected cTrader request type'),
            };
        });
        $factory = Mockery::mock(DemoClientFactory::class);
        $factory->shouldReceive('make')->once()->andReturn($client);
        $this->app->instance(DemoClientFactory::class, $factory);

        return $client;
    }
}
