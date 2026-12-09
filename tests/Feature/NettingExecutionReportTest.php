<?php

namespace Tests\Feature;

use App\Jobs\GenerateReportExport;
use App\Models\CTraderCommand;
use App\Models\CTraderCopy;
use App\Models\ReportExport;
use App\Models\TerminalCommand;
use App\Models\TerminalNettingCommand;
use App\Models\User;
use App\Services\ReportExports;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class NettingExecutionReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_netting_report_uses_its_own_ledger_and_public_frozen_symbols_lots_and_status_contract(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-08T10:00:00Z'));
        $command = TerminalNettingCommand::factory()->create(['status' => 'filled', 'requested_volume_micros' => 125000]);
        $command->copy->update(['symbol' => 'XAUUSD.m', 'target_symbol' => 'GOLD.a', 'side' => 'sell']);
        TerminalCommand::factory()->create(['terminal_copy_id' => $command->terminal_copy_id, 'user_id' => $command->user_id, 'status' => 'filled']);
        TerminalNettingCommand::factory()->create();
        Http::preventStrayRequests();

        $response = $this->actingAs(User::findOrFail($command->user_id))->getJson('/api/v1/execution-reports?source=netting')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(1, 'data')
            ->assertJsonPath('statuses', ['queued', 'dispatched', 'unknown', 'filled', 'rejected', 'cancelled']);

        $row = $response->json('data.0');
        $this->assertSame($command->id, $row['id']);
        $this->assertSame('netting', $row['source']);
        $this->assertSame('open', $row['action']);
        $this->assertSame('XAUUSD.m', $row['source_symbol']);
        $this->assertSame('GOLD.a', $row['target_symbol']);
        $this->assertSame('sell', $row['side']);
        $this->assertSame('0.125000', $row['volume']);
        $this->assertSame('lots', $row['volume_unit']);
        $this->assertSame('2026-12-08T10:00:00+00:00', $row['occurred_at']);
        $response->assertDontSee('payload')->assertDontSee('history_digest')->assertDontSee('magic')->assertDontSee('seen_deals');
        Http::assertNothingSent();
    }

    public function test_netting_filters_enforce_tenant_ownership_account_rule_symbol_and_status_before_pagination(): void
    {
        $this->freezeTime();
        $command = TerminalNettingCommand::factory()->create(['status' => 'cancelled']);
        $copy = $command->copy;
        $rule = $copy->rule;
        $other = TerminalNettingCommand::factory()->create(['status' => 'cancelled']);
        $this->actingAs(User::findOrFail($command->user_id));
        $query = http_build_query(['source' => 'netting', 'status' => 'cancelled', 'account_id' => $rule->follower_account_id, 'rule_id' => $rule->id, 'source_symbol' => $copy->symbol]);

        $this->getJson('/api/v1/execution-reports?'.$query)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $command->id);
        $this->getJson('/api/v1/execution-reports?source=netting&status=unknown')->assertOk()->assertJsonPath('data', []);
        $this->getJson('/api/v1/execution-reports?source=netting&source_symbol=FOREIGN')->assertOk()->assertJsonPath('data', []);
        $this->getJson('/api/v1/execution-reports?source=netting&rule_id='.$other->copy->copy_rule_id)->assertNotFound();
        $this->getJson('/api/v1/execution-reports?source=netting&account_id='.$other->copy->rule->follower_account_id)->assertNotFound();
        $this->getJson('/api/v1/execution-reports?source=netting&status=retry_requested')->assertUnprocessable()->assertJsonValidationErrors('status');
        $copy->update(['user_id' => $other->user_id]);
        $this->getJson('/api/v1/execution-reports?source=netting')->assertOk()->assertJsonPath('data', []);
    }

    public function test_netting_keyset_pages_do_not_merge_with_terminal_commands_or_repeat_equal_timestamp_rows(): void
    {
        $this->freezeTime();
        $command = TerminalNettingCommand::factory()->create(['status' => 'filled']);
        $commands = TerminalNettingCommand::factory()->count(50)->create(['terminal_netting_ledger_id' => $command->terminal_netting_ledger_id,
            'terminal_copy_id' => $command->terminal_copy_id, 'user_id' => $command->user_id, 'status' => 'filled']);
        $terminal = TerminalCommand::factory()->create(['terminal_copy_id' => $command->terminal_copy_id, 'user_id' => $command->user_id]);
        $this->actingAs(User::findOrFail($command->user_id));

        $first = $this->getJson('/api/v1/execution-reports?source=netting')->assertOk()->assertJsonCount(50, 'data');
        $second = $this->getJson('/api/v1/execution-reports?source=netting&cursor='.urlencode($first->json('next_cursor')))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('next_cursor', null);

        $ids = [...array_column($first->json('data'), 'id'), ...array_column($second->json('data'), 'id')];
        $this->assertSame([...$commands->pluck('id')->reverse()->values()->all(), $command->id], $ids);
        $this->getJson('/api/v1/execution-reports?source=terminals')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $terminal->id);
    }

    public function test_netting_immediate_and_background_csv_use_the_same_units_and_the_background_watermark(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-08T10:00:00Z'));
        config(['reports.export_disk' => 'report_exports', 'filesystems.disks.report_exports' => ['driver' => 'local', 'root' => storage_path('app/report-exports'),
            'serve' => false, 'visibility' => 'private', 'throw' => true]]);
        Storage::fake('report_exports');
        Queue::fake([GenerateReportExport::class]);
        $command = TerminalNettingCommand::factory()->create(['status' => 'filled', 'requested_volume_micros' => 125000]);
        TerminalNettingCommand::factory()->create();
        $this->actingAs(User::findOrFail($command->user_id));

        $immediate = $this->getJson('/api/v1/execution-reports/export?source=netting')->assertOk()
            ->assertDownload('duplikat-netting-2026-12-01-2026-12-08.csv');
        $requested = $this->postJson('/api/v1/report-exports', ['source' => 'netting', 'idempotency_key' => (string) Str::uuid()])->assertAccepted();
        $export = ReportExport::findOrFail($requested->json('export.id'));
        TerminalNettingCommand::factory()->create(['terminal_netting_ledger_id' => $command->terminal_netting_ledger_id,
            'terminal_copy_id' => $command->terminal_copy_id, 'user_id' => $command->user_id]);

        (new GenerateReportExport($export->id, $export->generation, $export->run_token))->handle(app(ReportExports::class));

        $this->assertSame('ready', $export->fresh()->status);
        $this->assertSame(1, $export->fresh()->rows);
        $content = Storage::disk('report_exports')->get($export->file_key);
        $this->assertSame($immediate->streamedContent(), $content);
        $this->assertStringContainsString(',netting,', $content);
        $this->assertStringContainsString(',0.125000,lots', $content);
        $this->get('/api/v1/report-exports/'.$export->id.'/download')->assertOk()->assertDownload('duplikat-netting-2026-12-01-2026-12-08.csv');
        Queue::assertPushed(GenerateReportExport::class, 1);
    }

    public function test_ctrader_pending_amendments_and_cancellations_are_visible_without_inventing_a_cancel_volume(): void
    {
        $this->freezeTime();
        $copy = CTraderCopy::factory()->create(['source_side' => 1, 'master_position_id' => 'order-101', 'status' => 'pending_order']);
        $amend = CTraderCommand::factory()->create(['ctrader_copy_id' => $copy->id, 'kind' => 'pending_amend', 'status' => 'unknown', 'requested_volume' => 1250000]);
        $protection = CTraderCommand::factory()->create(['ctrader_copy_id' => $copy->id, 'kind' => 'pending_amend', 'status' => 'filled', 'requested_volume' => 0]);
        $cancel = CTraderCommand::factory()->create(['ctrader_copy_id' => $copy->id, 'kind' => 'pending_cancel', 'status' => 'superseded', 'requested_volume' => 0]);

        $response = $this->actingAs(User::findOrFail($copy->user_id))->getJson('/api/v1/execution-reports?source=ctrader')->assertOk()->assertJsonCount(3, 'data');
        $rows = collect($response->json('data'))->keyBy('id');

        $this->assertSame('pending_amend', $rows[$amend->id]['action']);
        $this->assertSame('12500.00', $rows[$amend->id]['volume']);
        $this->assertSame('broker_units', $rows[$amend->id]['volume_unit']);
        $this->assertNull($rows[$protection->id]['volume']);
        $this->assertSame('pending_cancel', $rows[$cancel->id]['action']);
        $this->assertNull($rows[$cancel->id]['volume']);
        $csv = $this->getJson('/api/v1/execution-reports/export?source=ctrader')->assertOk()->streamedContent();
        $this->assertStringContainsString(',pending_amend,unknown,', $csv);
        $this->assertStringContainsString(',pending_cancel,superseded,', $csv);
    }
}
