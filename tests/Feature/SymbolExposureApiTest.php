<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\TradingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SymbolExposureApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_symbol_caps_round_trip_with_audit_and_omitted_updates_preserve_the_saved_limit(): void
    {
        $owner = User::factory()->create();
        $id = $this->actingAs($owner)->postJson('/api/v1/accounts', [...$this->body(), 'max_symbol_exposure_micros' => '500000'])
            ->assertCreated()->assertJsonPath('max_symbol_exposure_micros', 500000)->assertJsonPath('config_version', 0)->json('id');
        $this->getJson('/api/v1/overview')->assertOk()->assertJsonPath('accounts.0.max_symbol_exposure_micros', 500000);
        $this->getJson('/api/v1/accounts')->assertOk()->assertJsonPath('data.0.max_symbol_exposure_micros', 500000);
        $this->assertSame(500000, AuditEntry::where('action', 'account.created')->sole()->context['max_symbol_exposure_micros']);
        $this->patchJson('/api/v1/accounts/'.$id, ['expected_version' => 0, 'max_order_micros' => 750000])
            ->assertOk()->assertJsonPath('max_symbol_exposure_micros', 500000)->assertJsonPath('config_version', 1);
        $this->assertSame(['max_order_micros' => 750000], AuditEntry::where('action', 'account.updated')->sole()->context['changes']);
        $this->patchJson('/api/v1/accounts/'.$id, ['expected_version' => 1, 'max_symbol_exposure_micros' => '250000'])
            ->assertOk()->assertJsonPath('max_symbol_exposure_micros', 250000)->assertJsonPath('config_version', 2);

        $this->patchJson('/api/v1/accounts/'.$id, ['expected_version' => 2, 'max_symbol_exposure_micros' => null])
            ->assertOk()->assertJsonPath('max_symbol_exposure_micros', null)->assertJsonPath('config_version', 3);

        $account = TradingAccount::findOrFail($id);
        $this->assertNull($account->max_symbol_exposure_micros);
        $this->assertSame(750000, $account->max_order_micros);
        $this->assertSame(5000000, $account->max_exposure_micros);
        $this->assertSame(['max_symbol_exposure_micros' => null], AuditEntry::where('action', 'account.updated')->orderByDesc('id')->firstOrFail()->context['changes']);
    }

    public function test_existing_clients_and_direct_database_creations_default_to_no_symbol_cap(): void
    {
        $owner = User::factory()->create();
        $id = $this->actingAs($owner)->postJson('/api/v1/accounts', $this->body())
            ->assertCreated()->assertJsonPath('max_symbol_exposure_micros', null)->json('id');
        $directId = DB::table('trading_accounts')->insertGetId([...$this->body(), 'login' => 'imported', 'user_id' => $owner->id]);

        $this->assertDatabaseHas('trading_accounts', ['id' => $id, 'max_symbol_exposure_micros' => null]);
        $this->assertNull(TradingAccount::findOrFail($directId)->max_symbol_exposure_micros);
        $this->assertNull(AuditEntry::sole()->context['max_symbol_exposure_micros']);
    }

    #[DataProvider('supportedModes')]
    public function test_owned_accounts_in_each_environment_can_set_limits_independently_of_global_limits(string $mode): void
    {
        $owner = User::factory()->create();
        $account = TradingAccount::create([...$this->body(), 'user_id' => $owner->id, 'mode' => $mode, 'max_open_positions' => 3]);

        $this->actingAs($owner)->patchJson('/api/v1/accounts/'.$account->id, ['expected_version' => 0, 'max_symbol_exposure_micros' => 1000000000])
            ->assertOk()->assertJsonPath('max_symbol_exposure_micros', 1000000000)->assertJsonPath('max_open_positions', 3);

        $account->refresh();
        $this->assertSame(1000000000, $account->max_symbol_exposure_micros);
        $this->assertSame(1000000, $account->max_order_micros);
        $this->assertSame(5000000, $account->max_exposure_micros);
        $this->assertSame($mode, $account->mode);
        $this->assertSame(1, $account->config_version);
    }

    public static function supportedModes(): array
    {
        return ['paper' => ['paper'], 'terminal demo' => ['terminal_demo'], 'cTrader demo' => ['ctrader_demo']];
    }

    #[DataProvider('validCaps')]
    public function test_integer_boundaries_and_numeric_strings_are_preserved_exactly(int|string $cap, int $expected): void
    {
        $owner = User::factory()->create();

        $id = $this->actingAs($owner)->postJson('/api/v1/accounts', [...$this->body(), 'max_symbol_exposure_micros' => $cap])
            ->assertCreated()->assertJsonPath('max_symbol_exposure_micros', $expected)->json('id');

        $this->assertSame($expected, TradingAccount::findOrFail($id)->max_symbol_exposure_micros);
        $this->assertSame($expected, AuditEntry::sole()->context['max_symbol_exposure_micros']);
    }

    public static function validCaps(): array
    {
        return ['minimum' => [10000, 10000], 'maximum' => [1000000000, 1000000000], 'integer string' => ['123456', 123456]];
    }

    #[DataProvider('invalidCaps')]
    public function test_invalid_caps_return_422_without_creating_or_modifying_an_account(mixed $cap): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner)->postJson('/api/v1/accounts', [...$this->body(), 'max_symbol_exposure_micros' => $cap], [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable()->assertJsonValidationErrors('max_symbol_exposure_micros');
        $this->assertDatabaseCount('trading_accounts', 0);
        $account = TradingAccount::create([...$this->body(), 'user_id' => $owner->id, 'max_symbol_exposure_micros' => 500000]);

        $this->patchJson('/api/v1/accounts/'.$account->id, ['expected_version' => 0, 'max_symbol_exposure_micros' => $cap], [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable()->assertJsonValidationErrors('max_symbol_exposure_micros');

        $this->assertSame(500000, $account->fresh()->max_symbol_exposure_micros);
        $this->assertSame(0, $account->fresh()->config_version);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public static function invalidCaps(): array
    {
        return [
            'zero' => [0], 'negative' => [-1], 'below minimum' => [9999], 'above maximum' => [1000000001],
            'fraction' => [10000.5], 'true' => [true], 'false' => [false], 'array' => [[]],
            'scientific notation' => ['1e4'], 'decimal string' => ['10000.0'], 'text' => ['invalid'],
        ];
    }

    public function test_an_integral_float_is_rejected_with_the_integer_micro_lot_message(): void
    {
        $owner = User::factory()->create();

        $this->actingAs($owner)->postJson('/api/v1/accounts', [...$this->body(), 'max_symbol_exposure_micros' => 10000.0], [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable()->assertJsonPath('errors.max_symbol_exposure_micros.0', 'Il limite per simbolo deve essere un numero intero di micro-lotti da 10000 a 1000000000.');

        $this->assertDatabaseCount('trading_accounts', 0);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_authentication_tenant_ownership_and_revoked_sessions_protect_the_new_limit(): void
    {
        $owner = User::factory()->create();
        $account = TradingAccount::create([...$this->body(), 'user_id' => $owner->id]);
        $this->postJson('/api/v1/accounts', [...$this->body(), 'max_symbol_exposure_micros' => 500000])->assertUnauthorized();
        $this->patchJson('/api/v1/accounts/'.$account->id, ['max_symbol_exposure_micros' => 500000])->assertUnauthorized();
        $this->actingAs(User::factory()->create())->patchJson('/api/v1/accounts/'.$account->id, ['expected_version' => 0, 'max_symbol_exposure_micros' => 500000])->assertNotFound();
        $this->actingAs($owner)->withSession(['auth.version' => 0]);
        $owner->forceFill(['auth_version' => 1])->save();

        $this->actingAs($owner->fresh())->patchJson('/api/v1/accounts/'.$account->id, ['expected_version' => 0, 'max_symbol_exposure_micros' => 500000])->assertUnauthorized();

        $this->assertNull($account->fresh()->max_symbol_exposure_micros);
        $this->assertSame(0, $account->fresh()->config_version);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_symbol_limit_creation_and_updates_require_csrf_outside_the_test_environment(): void
    {
        $owner = User::factory()->create();
        $account = TradingAccount::create([...$this->body(), 'user_id' => $owner->id]);
        $environment = $this->app->environment();
        $this->app->detectEnvironment(fn (): string => 'local');
        try {
            $this->actingAs($owner)->postJson('/api/v1/accounts', [...$this->body(), 'login' => 'other', 'max_symbol_exposure_micros' => 500000])->assertStatus(419);
            $this->patchJson('/api/v1/accounts/'.$account->id, ['expected_version' => 0, 'max_symbol_exposure_micros' => 500000])->assertStatus(419);
        } finally {
            $this->app->detectEnvironment(fn (): string => $environment);
        }

        $this->assertDatabaseCount('trading_accounts', 1);
        $this->assertNull($account->fresh()->max_symbol_exposure_micros);
        $this->assertSame(0, $account->fresh()->config_version);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_a_stale_version_cannot_raise_a_symbol_cap_changed_by_another_tab(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $account = TradingAccount::create([...$this->body(), 'user_id' => $owner->id, 'max_symbol_exposure_micros' => 1000000]);
        $this->actingAs($owner)->patchJson('/api/v1/accounts/'.$account->id, ['expected_version' => 0, 'max_symbol_exposure_micros' => 500000])
            ->assertOk()->assertJsonPath('config_version', 1);

        $this->patchJson('/api/v1/accounts/'.$account->id, ['expected_version' => 0, 'max_symbol_exposure_micros' => 1000000])
            ->assertConflict()->assertJsonPath('code', 'configuration_conflict');

        $this->assertSame(500000, $account->fresh()->max_symbol_exposure_micros);
        $this->assertSame(1, $account->fresh()->config_version);
        $this->assertSame(['max_symbol_exposure_micros' => 500000], AuditEntry::sole()->context['changes']);
    }

    public function test_global_exposure_validation_still_rolls_back_the_symbol_cap(): void
    {
        $owner = User::factory()->create();
        $account = TradingAccount::create([...$this->body(), 'user_id' => $owner->id]);
        $this->actingAs($owner)->postJson('/api/v1/accounts', [...$this->body(), 'max_exposure_micros' => 500000, 'max_symbol_exposure_micros' => 250000])
            ->assertUnprocessable()->assertJsonValidationErrors('max_exposure_micros');

        $this->patchJson('/api/v1/accounts/'.$account->id, ['expected_version' => 0, 'max_order_micros' => 10000000, 'max_symbol_exposure_micros' => 250000])
            ->assertUnprocessable()->assertJsonValidationErrors('configuration');

        $this->assertDatabaseCount('trading_accounts', 1);
        $this->assertNull($account->fresh()->max_symbol_exposure_micros);
        $this->assertSame(1000000, $account->fresh()->max_order_micros);
        $this->assertSame(5000000, $account->fresh()->max_exposure_micros);
        $this->assertSame(0, $account->fresh()->config_version);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_a_failed_create_audit_rolls_back_the_entire_account(): void
    {
        $owner = User::factory()->create();
        Event::listen('eloquent.creating: '.AuditEntry::class, function (): never {
            throw new RuntimeException('Symbol cap audit unavailable');
        });
        Exceptions::fake([RuntimeException::class]);

        $this->actingAs($owner)->postJson('/api/v1/accounts', [...$this->body(), 'max_symbol_exposure_micros' => 500000])->assertStatus(500);

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Symbol cap audit unavailable');
        $this->assertDatabaseCount('trading_accounts', 0);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_a_failed_update_audit_rolls_back_the_cap_and_configuration_version(): void
    {
        $owner = User::factory()->create();
        $account = TradingAccount::create([...$this->body(), 'user_id' => $owner->id, 'max_symbol_exposure_micros' => 500000]);
        Event::listen('eloquent.creating: '.AuditEntry::class, function (): never {
            throw new RuntimeException('Symbol cap audit unavailable');
        });
        Exceptions::fake([RuntimeException::class]);

        $this->actingAs($owner)->patchJson('/api/v1/accounts/'.$account->id, ['expected_version' => 0, 'max_symbol_exposure_micros' => 250000])->assertStatus(500);

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Symbol cap audit unavailable');
        $this->assertSame(500000, $account->fresh()->max_symbol_exposure_micros);
        $this->assertSame(0, $account->fresh()->config_version);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_rollback_cannot_remove_a_configured_symbol_cap(): void
    {
        $owner = User::factory()->create();
        $account = TradingAccount::create([...$this->body(), 'user_id' => $owner->id, 'max_symbol_exposure_micros' => 10000]);
        $migration = require database_path('migrations/2026_12_06_200858_add_max_symbol_exposure_to_trading_accounts.php');
        try {
            $migration->down();
            $this->fail('Configured symbol caps must remain available.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('configured limits', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('trading_accounts', 'max_symbol_exposure_micros'));
        $this->assertSame(10000, $account->fresh()->max_symbol_exposure_micros);
    }

    /** @return array{name: string, platform: string, broker: string, login: string, max_order_micros: int, max_exposure_micros: int} */
    private function body(): array
    {
        return ['name' => 'Follower', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'paper-follower',
            'max_order_micros' => 1000000, 'max_exposure_micros' => 5000000];
    }
}
