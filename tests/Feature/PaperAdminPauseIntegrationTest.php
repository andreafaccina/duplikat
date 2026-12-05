<?php

namespace Tests\Feature;

use App\Jobs\ProcessCopyExecution;
use App\Models\BillingUsage;
use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\PaperPosition;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\EventIngestor;
use App\Trading\PaperAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PaperAdminPauseIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_customer_cannot_remove_the_administrative_hold_with_their_own_pause_endpoint(): void
    {
        [$administrator, $owner, $master] = $this->scenario();
        $owner->forceFill(['copy_paused' => true])->save();
        $this->pause($administrator, $owner, true, 0)->assertOk()->assertJsonPath('customer.admin_copy_paused', true);

        $this->actingAs($owner)->putJson('/api/v1/copy-pause', ['paused' => false])->assertOk()->assertJsonPath('admin_copy_paused', true);
        $execution = $this->ingest($owner, $master, 'blocked_open');
        (new ProcessCopyExecution($execution->id))->handle(app(PaperAdapter::class));

        $this->assertSame('rejected', $execution->fresh()->status);
        $this->assertSame('admin_copy_pause', $execution->fresh()->reason);
        $this->assertTrue($owner->fresh()->admin_copy_paused);
        $this->assertFalse($owner->fresh()->copy_paused);
        $this->assertDatabaseCount('paper_positions', 0);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public function test_existing_positions_can_close_during_admin_hold_and_personal_pause_is_preserved_on_release(): void
    {
        [$administrator, $owner, $master] = $this->scenario();
        $open = $this->ingest($owner, $master, 'existing_position');
        (new ProcessCopyExecution($open->id))->handle(app(PaperAdapter::class));
        $owner->forceFill(['copy_paused' => true])->save();
        $this->pause($administrator, $owner, true, 0)->assertOk();

        $close = $this->ingest($owner, $master, 'existing_position', 'close');
        (new ProcessCopyExecution($close->id))->handle(app(PaperAdapter::class));

        $this->assertSame('simulated', $close->fresh()->status);
        $this->assertSame('closed', PaperPosition::sole()->status);
        $this->assertSame(1, BillingUsage::where('status', 'consumed')->count());
        $this->pause($administrator, $owner, false, 1)->assertOk()->assertJsonPath('customer.admin_copy_paused', false);
        $this->assertTrue($owner->fresh()->copy_paused);
        $next = $this->ingest($owner, $master, 'still_personally_paused');
        (new ProcessCopyExecution($next->id))->handle(app(PaperAdapter::class));
        $this->assertSame('global_pause', $next->fresh()->reason);
        $this->assertSame(1, BillingUsage::where('status', 'consumed')->count());
    }

    public function test_recovery_rechecks_admin_hold_without_duplicating_a_paper_open_or_quota(): void
    {
        [$administrator, $owner, $master] = $this->scenario();
        $execution = $this->ingest($owner, $master, 'recovered_under_hold');
        (new ProcessCopyExecution($execution->id))->failed(null);
        $this->pause($administrator, $owner, true, 0)->assertOk();

        $this->actingAs($owner->fresh())->postJson('/api/v1/paper-executions/'.$execution->id.'/retry', ['generation' => 1])
            ->assertAccepted()->assertJsonPath('execution.dispatch_generation', 2);
        (new ProcessCopyExecution($execution->id, 2))->handle(app(PaperAdapter::class));

        $this->assertSame('rejected', $execution->fresh()->status);
        $this->assertSame('admin_copy_pause', $execution->fresh()->reason);
        $this->assertSame(2, $execution->fresh()->dispatch_generation);
        $this->assertDatabaseCount('paper_positions', 0);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    /** @return array{User, User, TradingAccount} */
    private function scenario(): array
    {
        $this->freezeTime();
        $administrator = User::factory()->create(['is_admin' => true]);
        $owner = User::factory()->create();
        $accounts = [];
        foreach (['master', 'follower'] as $name) {
            $accounts[] = TradingAccount::create(['user_id' => $owner->id, 'name' => $name, 'platform' => 'paper', 'broker' => 'Paper', 'login' => $name])->refresh();
        }
        CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $accounts[0]->id, 'follower_account_id' => $accounts[1]->id, 'symbols' => ['EURUSD']]);

        return [$administrator, $owner, $accounts[0]];
    }

    private function ingest(User $owner, TradingAccount $master, string $reference, string $kind = 'open'): CopyExecution
    {
        [$event] = app(EventIngestor::class)->ingest($owner->id, ['event_id' => (string) Str::uuid(), 'master_account_id' => $master->id,
            'position_ref' => $reference, 'kind' => $kind, 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000]);

        return CopyExecution::where('trade_event_id', $event->id)->sole();
    }

    private function pause(User $administrator, User $owner, bool $paused, int $version): TestResponse
    {
        return $this->actingAs($administrator->fresh())->patchJson('/api/v1/admin/customers/'.$owner->id.'/copy-pause', [
            'paused' => $paused, 'expected_version' => $version, 'reason' => 'Verifica operativa richiesta',
        ]);
    }
}
