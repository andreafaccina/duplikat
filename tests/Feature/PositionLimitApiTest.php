<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\TradingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PositionLimitApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_position_cap_is_persisted_visible_and_audited_while_omitted_updates_preserve_it(): void
    {
        $owner = User::factory()->create();
        $id = $this->actingAs($owner)->postJson('/api/v1/accounts', [...$this->body(), 'max_open_positions' => '1'])
            ->assertCreated()->assertJsonPath('max_open_positions', 1)->json('id');
        $this->getJson('/api/v1/overview')->assertOk()->assertJsonPath('accounts.0.max_open_positions', 1);
        $this->assertSame(1, AuditEntry::where('action', 'account.created')->sole()->context['max_open_positions']);
        $this->patchJson('/api/v1/accounts/'.$id, ['max_order_micros' => 500000])->assertOk()->assertJsonPath('max_open_positions', 1);
        $this->patchJson('/api/v1/accounts/'.$id, ['max_open_positions' => 200])->assertOk()->assertJsonPath('max_open_positions', 200);

        $this->patchJson('/api/v1/accounts/'.$id, ['max_open_positions' => null])->assertOk()->assertJsonPath('max_open_positions', null);

        $this->assertNull(TradingAccount::findOrFail($id)->max_open_positions);
        $this->assertSame(['max_open_positions' => null], AuditEntry::where('action', 'account.updated')->orderByDesc('id')->firstOrFail()->context['changes']);
    }

    public function test_existing_clients_create_accounts_without_an_additional_position_cap(): void
    {
        $owner = User::factory()->create();

        $response = $this->actingAs($owner)->postJson('/api/v1/accounts', $this->body())
            ->assertCreated()->assertJsonPath('max_open_positions', null);

        $this->assertDatabaseHas('trading_accounts', ['id' => $response->json('id'), 'max_open_positions' => null]);
    }

    #[DataProvider('modes')]
    public function test_position_limits_can_be_changed_for_owned_accounts_in_each_supported_environment(string $mode): void
    {
        $owner = User::factory()->create();
        $account = TradingAccount::create([...$this->body(), 'user_id' => $owner->id, 'mode' => $mode]);

        $this->actingAs($owner)->patchJson('/api/v1/accounts/'.$account->id, ['max_open_positions' => 3])
            ->assertOk()->assertJsonPath('max_open_positions', 3);

        $this->assertSame(3, $account->fresh()->max_open_positions);
        $this->assertSame($mode, $account->fresh()->mode);
    }

    public static function modes(): array
    {
        return [['paper'], ['terminal_demo'], ['ctrader_demo']];
    }

    #[DataProvider('invalidCaps')]
    public function test_invalid_caps_return_422_without_creating_or_modifying_accounts(mixed $cap): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner)->postJson('/api/v1/accounts', [...$this->body(), 'max_open_positions' => $cap], [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable()->assertJsonValidationErrors('max_open_positions');
        $this->assertDatabaseCount('trading_accounts', 0);
        $account = TradingAccount::create([...$this->body(), 'user_id' => $owner->id]);

        $this->patchJson('/api/v1/accounts/'.$account->id, ['max_open_positions' => $cap], [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable()->assertJsonValidationErrors('max_open_positions');

        $this->assertNull($account->fresh()->max_open_positions);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public static function invalidCaps(): array
    {
        return [[0], [-1], [201], [1.5], [true], [1.0], [[]], ['1e2']];
    }

    public function test_authentication_tenant_ownership_and_session_revocation_protect_the_new_limit(): void
    {
        $owner = User::factory()->create();
        $account = TradingAccount::create([...$this->body(), 'user_id' => $owner->id]);
        $this->postJson('/api/v1/accounts', [...$this->body(), 'max_open_positions' => 3])->assertUnauthorized();
        $this->patchJson('/api/v1/accounts/'.$account->id, ['max_open_positions' => 3])->assertUnauthorized();
        $this->actingAs(User::factory()->create())->patchJson('/api/v1/accounts/'.$account->id, ['max_open_positions' => 3])->assertNotFound();
        $this->actingAs($owner)->withSession(['auth.version' => 0]);
        $owner->forceFill(['auth_version' => 1])->save();

        $this->actingAs($owner->fresh())->patchJson('/api/v1/accounts/'.$account->id, ['max_open_positions' => 3])->assertUnauthorized();

        $this->assertNull($account->fresh()->max_open_positions);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    private function body(): array
    {
        return ['name' => 'Follower', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'paper-follower',
            'max_order_micros' => 1000000, 'max_exposure_micros' => 5000000];
    }
}
