<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\CopyRule;
use App\Models\CTraderConnection;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\CTraderOAuth;
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\DemoClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ConfigurationVersionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_accounts_reject_a_stale_save_even_when_both_writes_happen_in_the_same_second(): void
    {
        $this->freezeTime();
        [$owner, $account] = $this->scenario();
        $this->actingAs($owner)->patchJson('/api/v1/accounts/'.$account->id, ['expected_version' => 0, 'max_order_micros' => 200000])
            ->assertOk()->assertJsonPath('config_version', 1);
        $savedAt = $account->fresh()->updated_at;

        $this->patchJson('/api/v1/accounts/'.$account->id, ['expected_version' => 0, 'max_order_micros' => 300000])
            ->assertConflict()->assertJsonPath('code', 'configuration_conflict')->assertHeader('Cache-Control', 'no-store, private');

        $account->refresh();
        $this->assertSame(200000, $account->max_order_micros);
        $this->assertSame(1, $account->config_version);
        $this->assertTrue($account->updated_at->equalTo($savedAt));
        $this->assertSame(['max_order_micros' => 200000], AuditEntry::sole()->context['changes']);
    }

    public function test_rules_reject_stale_toggles_and_allow_a_fresh_save_after_reloading(): void
    {
        $this->freezeTime();
        [$owner, , $rule] = $this->scenario();
        $this->actingAs($owner)->patchJson('/api/v1/rules/'.$rule->id, ['expected_version' => 0, 'enabled' => false])
            ->assertOk()->assertJsonPath('config_version', 1)->assertJsonPath('enabled', false);

        $this->patchJson('/api/v1/rules/'.$rule->id, ['expected_version' => 0, 'enabled' => true])
            ->assertConflict()->assertJsonPath('code', 'configuration_conflict');

        $this->assertFalse($rule->fresh()->enabled);
        $this->assertSame(['enabled' => false], AuditEntry::sole()->context['changes']);
        $this->getJson('/api/v1/overview')->assertOk()->assertJsonPath('rules.0.config_version', 1);
        $this->patchJson('/api/v1/rules/'.$rule->id, ['expected_version' => 1, 'enabled' => true])
            ->assertOk()->assertJsonPath('config_version', 2)->assertJsonPath('enabled', true);
        $this->assertDatabaseCount('audit_entries', 2);
    }

    #[DataProvider('configurationKinds')]
    public function test_legacy_and_noop_saves_increment_the_version_and_ignore_spoofed_counter_fields(string $kind): void
    {
        [$owner, $account, $rule] = $this->scenario();
        $target = $kind === 'accounts' ? $account : $rule;
        $body = $kind === 'accounts' ? ['status' => 'paused'] : ['enabled' => false];
        $url = '/api/v1/'.$kind.'/'.$target->id;
        $this->actingAs($owner)->patchJson($url, [...$body, 'config_version' => 999])->assertOk()->assertJsonPath('config_version', 1);
        $this->patchJson($url, $body)->assertOk()->assertJsonPath('config_version', 2);
        $this->patchJson($url, [...$body, 'expected_version' => '2'])->assertOk()->assertJsonPath('config_version', 3);

        $this->assertSame(3, $target->fresh()->config_version);
        foreach (AuditEntry::get() as $audit) {
            $this->assertSame($body, $audit->context['changes']);
        }
    }

    public static function configurationKinds(): array
    {
        return [['accounts'], ['rules']];
    }

    #[DataProvider('invalidVersions')]
    public function test_invalid_expected_versions_do_not_change_either_configuration(mixed $value): void
    {
        [$owner, $account, $rule] = $this->scenario();
        $this->actingAs($owner)->patchJson('/api/v1/accounts/'.$account->id, ['expected_version' => $value, 'status' => 'paused'], [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable()->assertJsonValidationErrors('expected_version');
        $this->patchJson('/api/v1/rules/'.$rule->id, ['expected_version' => $value, 'enabled' => false], [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable()->assertJsonValidationErrors('expected_version');

        $this->assertSame(0, $account->fresh()->config_version);
        $this->assertSame('active', $account->fresh()->status);
        $this->assertSame(0, $rule->fresh()->config_version);
        $this->assertTrue($rule->fresh()->enabled);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public static function invalidVersions(): array
    {
        return [[null], [-1], [4294967296], [0.0], [1.5], [true], [false], [[]], ['1e2'], ['version']];
    }

    #[DataProvider('configurationKinds')]
    public function test_versioned_mutations_still_require_authentication_ownership_and_a_current_session(string $kind): void
    {
        [$owner, $account, $rule] = $this->scenario();
        $target = $kind === 'accounts' ? $account : $rule;
        $url = '/api/v1/'.$kind.'/'.$target->id;
        $body = $kind === 'accounts' ? ['expected_version' => 0, 'status' => 'paused'] : ['expected_version' => 0, 'enabled' => false];
        $this->patchJson($url, $body)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->patchJson($url, $body)->assertNotFound()->assertJsonMissingPath('code');
        $this->actingAs($owner)->withSession(['auth.version' => 0]);
        $owner->forceFill(['auth_version' => 1])->save();
        $this->actingAs($owner->fresh())->patchJson($url, $body)->assertUnauthorized();

        $this->assertSame(0, $target->fresh()->config_version);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_versioned_mutations_remain_protected_by_csrf(): void
    {
        [$owner, $account, $rule] = $this->scenario();
        $environment = $this->app->environment();
        $this->app->detectEnvironment(fn (): string => 'local');
        try {
            $this->actingAs($owner)->patchJson('/api/v1/accounts/'.$account->id, ['expected_version' => 0, 'status' => 'paused'])->assertStatus(419);
            $this->patchJson('/api/v1/rules/'.$rule->id, ['expected_version' => 0, 'enabled' => false])->assertStatus(419);
        } finally {
            $this->app->detectEnvironment(fn (): string => $environment);
        }
        $this->assertSame(0, $account->fresh()->config_version);
        $this->assertSame(0, $rule->fresh()->config_version);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    #[DataProvider('configurationKinds')]
    public function test_exhausted_versions_never_wrap_and_reject_even_legacy_requests(string $kind): void
    {
        [$owner, $account, $rule] = $this->scenario();
        $target = $kind === 'accounts' ? $account : $rule;
        $target->forceFill(['config_version' => 4294967294])->save();
        $url = '/api/v1/'.$kind.'/'.$target->id;
        $body = $kind === 'accounts' ? ['status' => 'paused'] : ['enabled' => false];
        $this->actingAs($owner)->patchJson($url, [...$body, 'expected_version' => 4294967294])->assertOk()->assertJsonPath('config_version', 4294967295);

        foreach ([['expected_version' => 4294967295], [], ['expected_version' => 0]] as $version) {
            $this->patchJson($url, [...$body, ...$version])->assertConflict()->assertJsonPath('code', 'configuration_version_exhausted');
        }

        $this->assertSame(4294967295, $target->fresh()->config_version);
        $this->assertDatabaseCount('audit_entries', 1);
    }

    public function test_semantic_validation_failure_does_not_consume_a_version(): void
    {
        [$owner, $account] = $this->scenario();
        $this->actingAs($owner)->patchJson('/api/v1/accounts/'.$account->id, ['expected_version' => 0, 'max_order_micros' => 100000000])
            ->assertUnprocessable()->assertJsonValidationErrors('configuration');
        $this->assertSame(0, $account->fresh()->config_version);
        $this->assertDatabaseCount('audit_entries', 0);

        $this->patchJson('/api/v1/accounts/'.$account->id, ['expected_version' => 0, 'status' => 'paused'])->assertOk()->assertJsonPath('config_version', 1);
    }

    #[DataProvider('configurationKinds')]
    public function test_audit_failure_rolls_back_both_the_configuration_and_its_version(string $kind): void
    {
        [$owner, $account, $rule] = $this->scenario();
        $target = $kind === 'accounts' ? $account : $rule;
        Event::listen('eloquent.creating: '.AuditEntry::class, function (): never {
            throw new RuntimeException('Audit storage unavailable');
        });
        Exceptions::fake([RuntimeException::class]);
        $this->actingAs($owner)->patchJson('/api/v1/'.$kind.'/'.$target->id, $kind === 'accounts'
            ? ['expected_version' => 0, 'status' => 'paused'] : ['expected_version' => 0, 'enabled' => false])->assertStatus(500);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Audit storage unavailable');

        $this->assertSame(0, $target->fresh()->config_version);
        $this->assertSame('active', $account->fresh()->status);
        $this->assertTrue($rule->fresh()->enabled);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_creation_and_read_apis_expose_integer_zero_without_accepting_a_client_supplied_version(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $masterId = $this->postJson('/api/v1/accounts', [...$this->accountBody(), 'config_version' => 800])->assertCreated()->assertJsonPath('config_version', 0)->json('id');
        $followerId = $this->postJson('/api/v1/accounts', [...$this->accountBody(), 'login' => 'follower', 'config_version' => 900])->assertCreated()->assertJsonPath('config_version', 0)->json('id');
        $this->postJson('/api/v1/rules', ['master_account_id' => $masterId, 'follower_account_id' => $followerId, 'symbols' => ['EURUSD'], 'multiplier_bps' => 10000, 'config_version' => 1000])
            ->assertCreated()->assertJsonPath('config_version', 0);
        $this->getJson('/api/v1/accounts')->assertOk()->assertJsonPath('data.0.config_version', 0);
        $this->getJson('/api/v1/overview')->assertOk()->assertJsonPath('accounts.0.config_version', 0)->assertJsonPath('rules.0.config_version', 0);

        $account = TradingAccount::findOrFail($masterId);
        $account->fill(['config_version' => 700]);
        $rule = CopyRule::sole();
        $rule->fill(['config_version' => 700]);
        $this->assertSame(0, $account->config_version);
        $this->assertSame(0, $rule->config_version);
    }

    #[DataProvider('configurationKinds')]
    public function test_migration_refuses_to_drop_versions_used_by_either_table(string $kind): void
    {
        [, $account, $rule] = $this->scenario();
        ($kind === 'accounts' ? $account : $rule)->forceFill(['config_version' => 1])->save();
        $migration = require database_path('migrations/2026_12_06_183901_add_configuration_versions_to_trading_accounts_and_copy_rules.php');
        try {
            $migration->down();
            $this->fail('Used configuration versions must remain available.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('versioni', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('trading_accounts', 'config_version'));
        $this->assertTrue(Schema::hasColumn('copy_rules', 'config_version'));
    }

    public function test_database_defaults_initialize_accounts_and_rules_without_model_mass_assignment(): void
    {
        $owner = User::factory()->create();
        $masterId = DB::table('trading_accounts')->insertGetId([...$this->accountBody(), 'user_id' => $owner->id]);
        $followerId = DB::table('trading_accounts')->insertGetId([...$this->accountBody(), 'login' => 'follower', 'user_id' => $owner->id]);
        $ruleId = DB::table('copy_rules')->insertGetId(['user_id' => $owner->id, 'master_account_id' => $masterId, 'follower_account_id' => $followerId,
            'symbols' => json_encode(['EURUSD']), 'multiplier_bps' => 10000]);

        $this->assertSame(0, TradingAccount::findOrFail($masterId)->config_version);
        $this->assertSame(0, CopyRule::findOrFail($ruleId)->config_version);
    }

    public function test_disconnect_invalidates_old_account_toggles_once_and_saturates_without_blocking_revocation(): void
    {
        $connection = CTraderConnection::factory()->create();
        $account = $this->demoAccount($connection, '100', 4);
        $paused = $this->demoAccount($connection, '200', 7, 'paused');
        $exhausted = $this->demoAccount($connection, '300', 4294967295);
        $foreign = $this->demoAccount($connection, '400', 9);
        $foreign->update(['user_id' => User::factory()->create()->id]);
        $this->mock(DemoClientFactory::class)->shouldNotReceive('make');
        $this->actingAs(User::findOrFail($connection->user_id))->deleteJson('/api/v1/ctrader/connection')->assertNoContent();

        $this->assertSame(5, $account->fresh()->config_version);
        $this->assertSame(7, $paused->fresh()->config_version);
        $this->assertSame('paused', $exhausted->fresh()->status);
        $this->assertSame(4294967295, $exhausted->fresh()->config_version);
        $this->assertSame('active', $foreign->fresh()->status);
        $this->assertSame(9, $foreign->fresh()->config_version);
        $this->assertNull($connection->fresh()->access_token);
        $this->assertSame('revoked', $connection->fresh()->status);
        $this->patchJson('/api/v1/accounts/'.$account->id, ['expected_version' => 4, 'status' => 'active'])->assertConflict()->assertJsonPath('code', 'configuration_conflict');
        $this->patchJson('/api/v1/accounts/'.$exhausted->id, ['expected_version' => 4294967295, 'status' => 'active'])->assertConflict()->assertJsonPath('code', 'configuration_version_exhausted');

        app(CTraderOAuth::class)->disconnect($connection->fresh());
        $this->assertSame(5, $account->fresh()->config_version);
        $this->assertSame(7, $paused->fresh()->config_version);
        Http::assertNothingSent();
    }

    public function test_sync_only_invalidates_accounts_missing_from_the_grant_and_metadata_keeps_versions_stable(): void
    {
        $connection = CTraderConnection::factory()->create();
        $present = $this->demoAccount($connection, '100', 5);
        $missing = $this->demoAccount($connection, '200', 8);
        $paused = $this->demoAccount($connection, '300', 3, 'paused');
        $exhausted = $this->demoAccount($connection, '400', 4294967295);
        $this->discoveryClient([100, 500]);
        $this->actingAs(User::findOrFail($connection->user_id))->postJson('/api/v1/ctrader/sync')->assertOk()->assertJsonPath('imported', 2);

        $this->assertSame(5, $present->fresh()->config_version);
        $this->assertSame('active', $present->fresh()->status);
        $this->assertSame(9, $missing->fresh()->config_version);
        $this->assertSame('paused', $missing->fresh()->status);
        $this->assertSame(3, $paused->fresh()->config_version);
        $this->assertSame('paused', $exhausted->fresh()->status);
        $this->assertSame(4294967295, $exhausted->fresh()->config_version);
        $this->assertSame(0, TradingAccount::where('broker_account_id', '500')->sole()->config_version);
        $this->patchJson('/api/v1/accounts/'.$missing->id, ['expected_version' => 8, 'status' => 'active'])->assertConflict()->assertJsonPath('code', 'configuration_conflict');
        Http::assertNothingSent();
    }

    /** @return array{User, TradingAccount, CopyRule} */
    private function scenario(): array
    {
        $owner = User::factory()->create();
        $master = TradingAccount::create([...$this->accountBody(), 'user_id' => $owner->id]);
        $follower = TradingAccount::create([...$this->accountBody(), 'login' => 'follower', 'user_id' => $owner->id]);
        $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->id, 'follower_account_id' => $follower->id,
            'symbols' => ['EURUSD'], 'multiplier_bps' => 10000]);

        return [$owner, $master, $rule];
    }

    private function accountBody(): array
    {
        return ['name' => 'Account', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'master',
            'max_order_micros' => 1000000, 'max_exposure_micros' => 5000000];
    }

    private function demoAccount(CTraderConnection $connection, string $brokerId, int $version, string $status = 'active'): TradingAccount
    {
        $account = TradingAccount::create(['user_id' => $connection->user_id, 'ctrader_connection_id' => $connection->id,
            'broker_account_id' => $brokerId, 'name' => 'Demo', 'platform' => 'ctrader', 'mode' => 'ctrader_demo', 'broker' => 'cTrader demo',
            'login' => $brokerId, 'account_type' => 'HEDGED', 'currency' => 'EUR', 'status' => $status]);
        $account->forceFill(['config_version' => $version])->save();

        return $account;
    }

    /** @param list<int> $accountIds */
    private function discoveryClient(array $accountIds): void
    {
        config(['ctrader.client_id' => 'fake-app', 'ctrader.client_secret' => 'fake-secret', 'ctrader.redirect_uri' => 'https://duplikat.test/api/v1/ctrader/callback']);
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('connect')->once();
        $client->shouldReceive('close')->once();
        $client->shouldReceive('request')->andReturnUsing(function (int $type, array $payload) use ($accountIds): array {
            return match ($type) {
                2149 => ['permissionScope' => 'SCOPE_TRADE', 'ctidTraderAccount' => array_map(fn (int $id): array => ['ctidTraderAccountId' => $id, 'isLive' => false], $accountIds)],
                2102 => ['ctidTraderAccountId' => $payload['ctidTraderAccountId']],
                2121 => ['trader' => ['ctidTraderAccountId' => $payload['ctidTraderAccountId'], 'accessRights' => 'FULL_ACCESS', 'accountType' => 'HEDGED', 'depositAssetId' => 2, 'traderLogin' => $payload['ctidTraderAccountId']]],
                2112 => ['asset' => [['assetId' => 2, 'name' => 'USD']]],
                2114 => ['symbol' => [['symbolId' => 1, 'symbolName' => 'EURUSD', 'enabled' => true]]],
                2116 => ['symbol' => [['symbolId' => 1, 'tradingMode' => 'ENABLED', 'lotSize' => 10000000, 'minVolume' => 100000, 'maxVolume' => 1000000000, 'stepVolume' => 100000]]],
                default => throw new RuntimeException('Unexpected cTrader request type'),
            };
        });
        $this->mock(DemoClientFactory::class)->shouldReceive('make')->once()->andReturn($client);
    }
}
