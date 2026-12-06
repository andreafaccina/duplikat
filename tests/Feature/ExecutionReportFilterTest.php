<?php

namespace Tests\Feature;

use App\Jobs\GenerateReportExport;
use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\CTraderCommand;
use App\Models\CTraderConnection;
use App\Models\CTraderCopy;
use App\Models\ReportExport;
use App\Models\TerminalCommand;
use App\Models\TerminalCopy;
use App\Models\TradeEvent;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\ReportExports;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ExecutionReportFilterTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('sources')]
    public function test_account_rule_and_source_symbol_filters_are_shared_by_json_and_csv(string $source): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-06T10:00:00Z'));
        [$owner, $rule, $selected] = $this->record($source);
        [, $otherRule] = $this->record($source, $owner);
        $this->record($source);
        TradingAccount::whereKey($rule->master_account_id)->update(['mode' => 'paper', 'status' => 'paused']);
        $this->actingAs($owner);
        $filters = ['account_id' => (string) $rule->master_account_id, 'rule_id' => (string) $rule->id, 'source_symbol' => 'EURUSD'];

        $response = $this->getJson($this->url($source, $filters))->assertOk()->assertJsonCount(1, 'data');

        $this->assertSame([$selected->id], array_column($response->json('data'), 'id'));
        $this->assertSame([...$this->base($source), 'account_id' => $rule->master_account_id, 'rule_id' => $rule->id, 'source_symbol' => 'EURUSD'], $response->json('filters'));
        $this->assertSame([$selected->id], array_map('intval', array_column($this->csv($this->getJson($this->url($source, $filters, true))->assertOk()->streamedContent()), 'id')));
        $this->getJson($this->url($source, ['account_id' => $rule->follower_account_id]))->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($this->url($source, ['account_id' => $rule->master_account_id, 'rule_id' => $otherRule->id]))->assertOk()->assertJsonCount(0, 'data');
    }

    public static function sources(): array
    {
        return [['paper'], ['terminals'], ['ctrader']];
    }

    public function test_source_symbol_uses_the_frozen_master_alias_case_and_literal_underscore(): void
    {
        $this->freezeTime();
        [$owner, $rule, $selected] = $this->record('terminals', symbol: 'EURUSD_m');
        foreach (['EURUSDxm', 'eurusd_m'] as $symbol) {
            $copy = TerminalCopy::factory()->create(['user_id' => $owner->id, 'copy_rule_id' => $rule->id, 'symbol' => $symbol, 'target_symbol' => 'EURUSD.a']);
            TerminalCommand::factory()->create(['terminal_copy_id' => $copy->id, 'status' => 'filled']);
        }
        $rule->update(['symbol_mappings' => ['EURUSD' => ['master' => 'EURUSD.new', 'follower' => 'EURUSD.new_target']]]);

        $response = $this->actingAs($owner)->getJson($this->url('terminals', ['source_symbol' => 'EURUSD_m']))->assertOk()->assertJsonCount(1, 'data');

        $response->assertJsonPath('data.0.id', $selected->id)->assertJsonPath('data.0.source_symbol', 'EURUSD_m');
        $this->getJson($this->url('terminals', ['source_symbol' => 'eurusd_m']))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.source_symbol', 'eurusd_m');
        $this->getJson($this->url('terminals', ['source_symbol' => 'EURUSD.a']))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_cursor_and_immediate_csv_keep_the_applied_rule_and_symbol_scope(): void
    {
        $this->freezeTime();
        [$owner, $rule, $first] = $this->record('terminals');
        $commands = TerminalCommand::factory()->count(51)->create(['terminal_copy_id' => $first->terminal_copy_id, 'status' => 'filled']);
        $this->record('terminals', $owner);
        $filters = ['rule_id' => $rule->id, 'source_symbol' => 'EURUSD'];
        $this->actingAs($owner);

        $page = $this->getJson($this->url('terminals', $filters))->assertOk()->assertJsonCount(50, 'data');
        $next = $this->getJson($this->url('terminals', [...$filters, 'cursor' => $page->json('next_cursor')]))->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('next_cursor', null);

        $this->assertSame([...$commands->pluck('id')->reverse()->values()->all(), $first->id], [...array_column($page->json('data'), 'id'), ...array_column($next->json('data'), 'id')]);
        $this->assertCount(52, $this->csv($this->getJson($this->url('terminals', $filters, true))->assertOk()->streamedContent()));
    }

    #[DataProvider('foreignFilters')]
    public function test_foreign_and_nonexistent_filter_references_return_the_same_404_without_export_work(string $field, bool $missing): void
    {
        $this->freezeTime();
        [$owner] = $this->record('paper');
        [, $foreign] = $this->record('paper');
        $id = $missing ? 999999 : ($field === 'account_id' ? $foreign->master_account_id : $foreign->id);
        $this->actingAs($owner);

        $this->getJson($this->url('paper', [$field => $id]))->assertNotFound();
        $this->getJson($this->url('paper', [$field => $id], true))->assertNotFound();
        $this->postJson('/api/v1/report-exports', [...$this->base('paper'), $field => $id, 'idempotency_key' => (string) Str::uuid()])->assertNotFound();

        $this->assertDatabaseCount('report_exports', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public static function foreignFilters(): array
    {
        return [['account_id', false], ['account_id', true], ['rule_id', false], ['rule_id', true]];
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_new_filter_values_return_422_without_creating_export_work(string $field, mixed $value): void
    {
        $this->actingAs(User::factory()->create());

        $this->postJson('/api/v1/report-exports', [...$this->base('paper'), $field => $value, 'idempotency_key' => (string) Str::uuid()], [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('report_exports', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public static function invalidFilters(): array
    {
        return [['account_id', 0], ['account_id', true], ['rule_id', 1.0], ['rule_id', []],
            ['source_symbol', 'EURUSD%'], ['source_symbol', 'EURUSD,GBPUSD'], ['source_symbol', str_repeat('A', 41)], ['source_symbol', 'ЕURUSD']];
    }

    public function test_async_exports_persist_normalized_filters_preserve_legacy_replays_and_filter_every_chunk(): void
    {
        $this->freezeTime();
        Storage::fake('report_exports');
        config(['reports.chunk_size' => 1]);
        [$owner, $rule, $selected] = $this->record('terminals', symbol: 'EURUSD_m');
        $this->record('terminals', $owner);
        $this->actingAs($owner);
        $legacy = [...$this->base('terminals'), 'idempotency_key' => (string) Str::uuid()];
        $legacyId = $this->postJson('/api/v1/report-exports', $legacy)->assertAccepted()->json('export.id');
        $this->postJson('/api/v1/report-exports', [...$legacy, 'account_id' => null, 'rule_id' => null, 'source_symbol' => null])
            ->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('export.id', $legacyId);
        $body = [...$this->base('terminals'), 'source_symbol' => 'EURUSD_m', 'rule_id' => (string) $rule->id,
            'account_id' => (string) $rule->follower_account_id, 'idempotency_key' => (string) Str::uuid()];

        $id = $this->postJson('/api/v1/report-exports', $body)->assertAccepted()->json('export.id');
        $this->postJson('/api/v1/report-exports', [...$body, 'source_symbol' => 'EURUSD'])->assertConflict();

        $export = ReportExport::findOrFail($id);
        $this->assertSameJsonObject([...$this->base('terminals'), 'account_id' => $rule->follower_account_id, 'rule_id' => $rule->id, 'source_symbol' => 'EURUSD_m'], $export->filters);
        (new GenerateReportExport($id, 1, $export->run_token))->handle(app(ReportExports::class));
        $rows = $this->csv($this->getJson('/api/v1/report-exports/'.$id.'/download')->assertOk()->streamedContent());
        $this->assertSame([(string) $selected->id], array_column($rows, 'id'));
        $this->assertSame('EURUSD_m', $rows[0]['source_symbol']);
    }

    public function test_async_filtering_keeps_parent_ownership_checks_after_request_acceptance(): void
    {
        $this->freezeTime();
        Storage::fake('report_exports');
        [$owner, $rule] = $this->record('ctrader');
        $id = $this->actingAs($owner)->postJson('/api/v1/report-exports', [...$this->base('ctrader'), 'account_id' => $rule->follower_account_id,
            'rule_id' => $rule->id, 'idempotency_key' => (string) Str::uuid()])->assertAccepted()->json('export.id');
        TradingAccount::whereKey($rule->master_account_id)->update(['user_id' => User::factory()->create()->id]);
        $export = ReportExport::findOrFail($id);

        (new GenerateReportExport($id, 1, $export->run_token))->handle(app(ReportExports::class));

        $this->assertSame(0, $export->fresh()->rows);
        $this->assertSame([], $this->csv($this->getJson('/api/v1/report-exports/'.$id.'/download')->assertOk()->streamedContent()));
    }

    private function base(string $source): array
    {
        return ['source' => $source, 'date_from' => now('UTC')->startOfMonth()->toDateString(), 'date_to' => now('UTC')->toDateString(), 'status' => null];
    }

    private function url(string $source, array $filters = [], bool $export = false): string
    {
        return '/api/v1/execution-reports'.($export ? '/export' : '').'?'.http_build_query([...$this->base($source), ...$filters]);
    }

    /** @return array{User, CopyRule, Model} */
    private function record(string $source, ?User $owner = null, string $symbol = 'EURUSD'): array
    {
        $owner ??= User::factory()->create();
        if ($source !== 'paper') {
            $attributes = ['user_id' => $owner->id, 'symbol' => $symbol, 'target_symbol' => 'EURUSD.a'];
            if ($source === 'ctrader' && ($connection = CTraderConnection::where('user_id', $owner->id)->first())) {
                $accounts = [];
                foreach (['master', 'follower'] as $name) {
                    $accounts[] = TradingAccount::create(['user_id' => $owner->id, 'name' => $name, 'platform' => 'ctrader', 'mode' => 'ctrader_demo',
                        'broker' => 'cTrader demo', 'login' => (string) Str::uuid(), 'ctrader_connection_id' => $connection->id]);
                }
                $attributes['copy_rule_id'] = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $accounts[0]->id,
                    'follower_account_id' => $accounts[1]->id, 'symbols' => ['EURUSD']])->id;
            }
            $copy = ($source === 'terminals' ? TerminalCopy::factory() : CTraderCopy::factory())->create($attributes);
            $record = $source === 'terminals'
                ? TerminalCommand::factory()->create(['terminal_copy_id' => $copy->id, 'status' => 'filled'])
                : CTraderCommand::factory()->create(['ctrader_copy_id' => $copy->id, 'status' => 'filled']);

            return [$owner, $copy->rule, $record];
        }
        $accounts = [];
        foreach (['master', 'follower'] as $name) {
            $accounts[] = TradingAccount::create(['user_id' => $owner->id, 'name' => $name, 'platform' => 'paper', 'broker' => 'Paper', 'login' => (string) Str::uuid()]);
        }
        $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $accounts[0]->id, 'follower_account_id' => $accounts[1]->id, 'symbols' => ['EURUSD']]);
        $event = TradeEvent::create(['user_id' => $owner->id, 'master_account_id' => $accounts[0]->id, 'event_id' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', Str::random()), 'position_ref' => (string) Str::uuid(), 'kind' => 'open', 'symbol' => $symbol, 'side' => 'buy', 'volume_micros' => 100000]);
        $record = CopyExecution::create(['user_id' => $owner->id, 'copy_rule_id' => $rule->id, 'trade_event_id' => $event->id, 'status' => 'simulated', 'volume_micros' => 100000]);

        return [$owner, $rule, $record];
    }

    /** @return list<array<string, string|null>> */
    private function csv(string $content): array
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, substr($content, 3));
        rewind($stream);
        $columns = fgetcsv($stream, escape: '');
        $rows = [];
        while (($row = fgetcsv($stream, escape: '')) !== false) {
            $rows[] = array_combine($columns, $row);
        }
        fclose($stream);

        return $rows;
    }
}
