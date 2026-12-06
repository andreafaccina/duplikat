<?php

namespace Tests\Feature;

use App\Jobs\ProcessCopyExecution;
use App\Models\AuditEntry;
use App\Models\BillingUsage;
use App\Models\BillingUsagePeriod;
use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\PaperPosition;
use App\Models\TradeEvent;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\PaperExecutionRecovery;
use App\Trading\PaperAdapter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PaperExecutionRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_open_is_requeued_with_a_new_generation_and_executes_once_on_the_real_database_queue(): void
    {
        [$owner, , , , $execution] = $this->scenario();

        $this->actingAs($owner)->postJson($this->url($execution), ['generation' => 1])->assertAccepted()
            ->assertJsonPath('execution.status', 'pending')->assertJsonPath('execution.dispatch_generation', 2)->assertJsonPath('replayed', false);

        $this->assertDatabaseCount('jobs', 1);
        $payload = json_decode(DB::table('jobs')->sole()->payload, true, flags: JSON_THROW_ON_ERROR);
        $job = unserialize($payload['data']['command']);
        $this->assertSame(2, $job->generation);
        $this->assertSame($execution->id, $job->executionId);
        $this->assertDatabaseCount('billing_usages', 0);
        $audit = AuditEntry::where('action', 'execution.recovery_requested')->sole();
        $this->assertSameJsonObject(['execution_id' => $execution->id, 'previous_generation' => 1, 'dispatch_generation' => 2], $audit->context);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'copy', '--once' => true])->assertSuccessful();
        $this->assertDatabaseHas('copy_executions', ['id' => $execution->id, 'status' => 'simulated', 'dispatch_generation' => 2, 'reason' => null]);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('paper_positions', 1);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_duplicate_recovery_is_idempotent_before_and_after_completion(): void
    {
        [$owner, , , , $execution] = $this->scenario();
        $this->actingAs($owner);
        $this->postJson($this->url($execution), ['generation' => 1])->assertAccepted();

        $this->postJson($this->url($execution), ['generation' => 1])->assertOk()->assertJsonPath('replayed', true);

        $this->assertDatabaseCount('jobs', 1);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'copy', '--once' => true])->assertSuccessful();
        $this->postJson($this->url($execution), ['generation' => 1])->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('execution.status', 'simulated');
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame(1, AuditEntry::where('action', 'execution.recovery_requested')->count());
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
    }

    public function test_old_jobs_and_failure_callbacks_cannot_touch_the_new_pending_generation(): void
    {
        [$owner, , , , $execution] = $this->scenario();
        $old = new ProcessCopyExecution($execution->id);
        app(PaperExecutionRecovery::class)->retry($owner->id, $execution->id, 1);

        $old->handle(app(PaperAdapter::class));
        $old->failed(new RuntimeException('An old failure'));

        $this->assertSame('pending', $execution->fresh()->status);
        $this->assertSame(2, $execution->fresh()->dispatch_generation);
        $this->assertDatabaseCount('paper_positions', 0);
        $this->assertDatabaseCount('billing_usages', 0);
        $this->assertDatabaseMissing('audit_entries', ['action' => 'execution.failed']);
        (new ProcessCopyExecution($execution->id, 2))->failed(null);
        $this->actingAs($owner)->postJson($this->url($execution), ['generation' => 1])->assertConflict();
        $this->assertSame('failed', $execution->fresh()->status);
        $this->assertDatabaseCount('jobs', 1);
        $this->postJson($this->url($execution), ['generation' => 2])->assertAccepted()->assertJsonPath('execution.dispatch_generation', 3);
        (new ProcessCopyExecution($execution->id, 2))->failed(null);
        $this->assertSame('pending', $execution->fresh()->status);
        $this->assertSame(3, $execution->fresh()->dispatch_generation);
        $this->assertDatabaseCount('jobs', 2);
    }

    public function test_legacy_serialized_jobs_without_generation_still_process_original_executions(): void
    {
        [, , , , $execution] = $this->scenario();
        $execution->update(['status' => 'pending', 'reason' => null, 'processed_at' => null]);
        $legacy = new ProcessCopyExecution($execution->id);
        unset($legacy->generation);
        $payload = serialize($legacy);

        $restored = unserialize($payload);
        $restored->handle(app(PaperAdapter::class));

        $this->assertStringNotContainsString('generation', $payload);
        $this->assertSame(1, $restored->generation);
        $this->assertSame('simulated', $execution->fresh()->status);
        $this->assertSame(1, $execution->fresh()->dispatch_generation);
    }

    public function test_recovery_state_job_and_audit_roll_back_together_when_the_transaction_fails(): void
    {
        [$owner, , , , $execution] = $this->scenario();
        $event = 'eloquent.created: '.AuditEntry::class;
        Event::listen($event, static function (): void {
            throw new RuntimeException('Audit storage unavailable');
        });
        try {
            app(PaperExecutionRecovery::class)->retry($owner->id, $execution->id, 1);
            $this->fail('A failed audit must roll back the recovery and its queue row.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit storage unavailable', $exception->getMessage());
        } finally {
            Event::forget($event);
        }

        $this->assertSame('failed', $execution->fresh()->status);
        $this->assertSame(1, $execution->fresh()->dispatch_generation);
        $this->assertSame('queue_attempts_exhausted', $execution->fresh()->reason);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_a_failed_open_cannot_be_recovered_after_a_master_close_was_rejected(): void
    {
        [$owner, , , $rule, $execution] = $this->scenario();
        $close = $this->event($owner, $rule, 'close');
        CopyExecution::create(['user_id' => $owner->id, 'trade_event_id' => $close->id, 'copy_rule_id' => $rule->id, 'status' => 'rejected', 'reason' => 'no_open_position']);

        $this->actingAs($owner)->postJson($this->url($execution), ['generation' => 1])->assertConflict();

        $this->assertSame('failed', $execution->fresh()->status);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('paper_positions', 0);
    }

    public function test_a_master_close_arriving_after_recovery_prevents_the_worker_from_reopening_the_position(): void
    {
        [$owner, , , $rule, $execution] = $this->scenario();
        app(PaperExecutionRecovery::class)->retry($owner->id, $execution->id, 1);
        $this->event($owner, $rule, 'close');

        (new ProcessCopyExecution($execution->id, 2))->handle(app(PaperAdapter::class));

        $this->assertSame('rejected', $execution->fresh()->status);
        $this->assertSame('recovery_source_closed', $execution->fresh()->reason);
        $this->assertDatabaseCount('paper_positions', 0);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    #[DataProvider('positionStates')]
    public function test_recovery_cannot_recreate_an_existing_position(string $state): void
    {
        [$owner, , $follower, $rule, $execution] = $this->scenario();
        PaperPosition::create(['user_id' => $owner->id, 'copy_rule_id' => $rule->id, 'follower_account_id' => $follower->id,
            'position_ref' => 'recovery_position', 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000, 'status' => $state]);

        $this->actingAs($owner)->postJson($this->url($execution), ['generation' => 1])->assertConflict();

        $this->assertDatabaseCount('paper_positions', 1);
        $this->assertDatabaseCount('jobs', 0);
    }

    public static function positionStates(): array
    {
        return ['open' => ['open'], 'closed' => ['closed']];
    }

    #[DataProvider('usageStates')]
    public function test_recovery_refuses_a_failed_open_with_an_existing_usage_reference(string $status): void
    {
        [$owner, , , , $execution] = $this->scenario();
        BillingUsage::create(['user_id' => $owner->id, 'reference' => 'paper:execution:'.$execution->id,
            'period_start' => '2026-12-01', 'status' => $status]);

        $this->actingAs($owner)->postJson($this->url($execution), ['generation' => 1])->assertConflict();

        $this->assertSame('failed', $execution->fresh()->status);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('billing_usages', 1);
    }

    public static function usageStates(): array
    {
        return ['reserved' => ['reserved'], 'consumed' => ['consumed'], 'released' => ['released']];
    }

    public function test_recovered_close_works_during_pause_and_preserves_original_consumed_quota(): void
    {
        [$owner, , , $rule, $execution] = $this->scenario('close');
        $owner->forceFill(['copy_paused' => true])->save();
        $rule->update(['enabled' => false, 'multiplier_bps' => 90000]);

        $this->actingAs($owner)->postJson($this->url($execution), ['generation' => 1])->assertAccepted();
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'copy', '--once' => true])->assertSuccessful();

        $this->assertSame('simulated', $execution->fresh()->status);
        $this->assertSame('closed', PaperPosition::sole()->status);
        $this->assertSame(100000, $execution->fresh()->volume_micros);
        $this->assertSame(1, BillingUsagePeriod::sole()->consumed_count);
        $this->assertDatabaseCount('billing_usages', 1);
    }

    #[DataProvider('invalidClosingState')]
    public function test_recovered_close_requires_the_original_open_execution_and_position_binding(string $state): void
    {
        [$owner, , , , $execution] = $this->scenario('close');
        if ($state === 'unconfirmed_open') {
            CopyExecution::where('id', '!=', $execution->id)->update(['status' => 'failed']);
        } else {
            PaperPosition::query()->update($state === 'closed_position' ? ['status' => 'closed'] : ['symbol' => 'GBPUSD']);
        }

        $this->actingAs($owner)->postJson($this->url($execution), ['generation' => 1])->assertConflict();

        $this->assertSame('failed', $execution->fresh()->status);
        $this->assertDatabaseCount('jobs', 0);
    }

    public static function invalidClosingState(): array
    {
        return ['unconfirmed_open' => ['unconfirmed_open'], 'closed_position' => ['closed_position'], 'wrong_symbol' => ['wrong_symbol']];
    }

    #[DataProvider('foreignParents')]
    public function test_recovery_hides_inconsistent_related_owners(string $parent): void
    {
        [$owner, $master, $follower, $rule, $execution] = $this->scenario();
        $foreign = User::factory()->create();
        if ($parent === 'event') {
            $execution->event->update(['user_id' => $foreign->id]);
        } elseif ($parent === 'rule') {
            $rule->update(['user_id' => $foreign->id]);
        } else {
            ($parent === 'master' ? $master : $follower)->update(['user_id' => $foreign->id]);
        }

        $this->actingAs($owner)->postJson($this->url($execution), ['generation' => 1])->assertNotFound();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame('failed', $execution->fresh()->status);
    }

    public static function foreignParents(): array
    {
        return ['event' => ['event'], 'rule' => ['rule'], 'master' => ['master'], 'follower' => ['follower']];
    }

    public function test_only_the_owner_can_recover_and_the_expected_generation_is_required(): void
    {
        [, , , , $execution] = $this->scenario();

        $this->postJson($this->url($execution), ['generation' => 1])->assertUnauthorized();
        $this->actingAs(User::factory()->create())->postJson($this->url($execution), ['generation' => 1])->assertNotFound();
        $this->actingAs(User::findOrFail($execution->user_id))->postJson($this->url($execution), [])->assertUnprocessable()->assertJsonValidationErrors('generation');
        $this->postJson($this->url($execution), ['generation' => 2])->assertConflict();
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_recovery_uses_the_current_month_quota_and_current_risk_configuration(): void
    {
        [$owner, , $follower, $rule, $execution] = $this->scenario();
        BillingUsagePeriod::factory()->create(['user_id' => $owner->id, 'period_start' => '2026-12-01', 'consumed_count' => 60]);
        $this->travelTo(CarbonImmutable::parse('2027-01-05T10:00:00Z'));
        $rule->update(['multiplier_bps' => 20000]);
        $follower->update(['max_order_micros' => 150000]);
        app(PaperExecutionRecovery::class)->retry($owner->id, $execution->id, 1);

        (new ProcessCopyExecution($execution->id, 2))->handle(app(PaperAdapter::class));

        $this->assertSame('rejected', $execution->fresh()->status);
        $this->assertSame('max_order_exceeded', $execution->fresh()->reason);
        $this->assertSame(60, BillingUsagePeriod::sole()->consumed_count);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public function test_recovered_open_from_an_old_month_consumes_quota_in_the_new_month(): void
    {
        [$owner, , , , $execution] = $this->scenario();
        BillingUsagePeriod::factory()->create(['user_id' => $owner->id, 'period_start' => '2026-12-01', 'consumed_count' => 60]);
        $this->travelTo(CarbonImmutable::parse('2027-01-05T10:00:00Z'));
        app(PaperExecutionRecovery::class)->retry($owner->id, $execution->id, 1);

        (new ProcessCopyExecution($execution->id, 2))->handle(app(PaperAdapter::class));

        $this->assertSame('simulated', $execution->fresh()->status);
        $this->assertDatabaseHas('billing_usage_periods', ['user_id' => $owner->id, 'period_start' => '2027-01-01', 'consumed_count' => 1]);
        $this->assertDatabaseHas('billing_usage_periods', ['user_id' => $owner->id, 'period_start' => '2026-12-01', 'consumed_count' => 60]);
    }

    public function test_a_nonpaper_account_is_not_recoverable(): void
    {
        [$owner, $master, , , $execution] = $this->scenario();
        $master->update(['mode' => 'ctrader_demo']);

        $this->actingAs($owner)->postJson($this->url($execution), ['generation' => 1])->assertConflict();

        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_rollback_cannot_remove_generations_after_recovery_has_occurred(): void
    {
        [$owner, , , , $execution] = $this->scenario();
        app(PaperExecutionRecovery::class)->retry($owner->id, $execution->id, 1);
        $migration = require database_path('migrations/2026_12_04_231215_add_dispatch_generation_to_copy_executions.php');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot remove paper dispatch generations');
        $migration->down();
    }

    /** @return array{User, TradingAccount, TradingAccount, CopyRule, CopyExecution} */
    private function scenario(string $kind = 'open'): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05T10:00:00Z'));
        $owner = User::factory()->create();
        $accounts = [];
        foreach (['master', 'follower'] as $name) {
            $accounts[] = TradingAccount::create(['user_id' => $owner->id, 'name' => $name, 'platform' => 'paper', 'broker' => 'Paper', 'login' => $name])->refresh();
        }
        [$master, $follower] = $accounts;
        $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'symbols' => ['EURUSD'], 'multiplier_bps' => 10000]);
        $open = $this->event($owner, $rule, 'open');
        $execution = CopyExecution::create(['user_id' => $owner->id, 'trade_event_id' => $open->id, 'copy_rule_id' => $rule->id,
            'status' => $kind === 'close' ? 'pending' : 'failed', 'reason' => $kind === 'close' ? null : 'queue_attempts_exhausted', 'processed_at' => $kind === 'close' ? null : now()]);
        if ($kind === 'close') {
            (new ProcessCopyExecution($execution->id))->handle(app(PaperAdapter::class));
            $close = $this->event($owner, $rule, 'close');
            $execution = CopyExecution::create(['user_id' => $owner->id, 'trade_event_id' => $close->id, 'copy_rule_id' => $rule->id,
                'status' => 'failed', 'reason' => 'queue_attempts_exhausted', 'processed_at' => now()]);
        }

        return [$owner, $master, $follower, $rule, $execution];
    }

    private function event(User $owner, CopyRule $rule, string $kind): TradeEvent
    {
        return TradeEvent::create(['user_id' => $owner->id, 'master_account_id' => $rule->master_account_id,
            'event_id' => (string) Str::uuid(), 'payload_hash' => hash('sha256', 'recovery_'.$kind), 'position_ref' => 'recovery_position',
            'kind' => $kind, 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000]);
    }

    private function url(CopyExecution $execution): string
    {
        return '/api/v1/paper-executions/'.$execution->id.'/retry';
    }
}
