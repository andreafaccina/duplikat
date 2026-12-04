<?php

namespace Tests\Feature;

use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\CTraderCommand;
use App\Models\CTraderCopy;
use App\Models\TerminalCommand;
use App\Models\TerminalCopy;
use App\Models\TradeEvent;
use App\Models\TradingAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ExecutionReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_reports_and_downloads_require_a_current_authenticated_session(): void
    {
        $this->getJson('/api/v1/execution-reports')->assertUnauthorized();
        $this->getJson('/api/v1/execution-reports/export')->assertUnauthorized();
        $owner = User::factory()->unverified()->create();
        $this->actingAs($owner)->withSession(['auth.version' => 0])->getJson('/api/v1/execution-reports')->assertOk();
        $owner->forceFill(['auth_version' => 1])->save();
        $this->actingAs($owner->fresh())->getJson('/api/v1/execution-reports')->assertUnauthorized();
    }

    public function test_paper_report_returns_only_the_public_contract_and_utc_month_defaults_without_side_effects(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        Http::fake();
        $execution = $this->paper();
        $before = $execution->fresh()->getRawOriginal();

        $response = $this->actingAs(User::findOrFail($execution->user_id))->getJson('/api/v1/execution-reports')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame([[
            'id' => $execution->id, 'source' => 'paper', 'occurred_at' => '2026-12-04T10:00:00+00:00',
            'rule_id' => $execution->copy_rule_id, 'action' => 'open', 'status' => 'simulated',
            'master_name' => 'Master paper', 'follower_name' => 'Follower paper', 'source_symbol' => 'EURUSD',
            'target_symbol' => 'EURUSD', 'side' => 'buy', 'volume' => '0.250000', 'volume_unit' => 'lots',
        ]], $response->json('data'));
        $this->assertSame(['source' => 'paper', 'date_from' => '2026-12-01', 'date_to' => '2026-12-04', 'status' => null], $response->json('filters'));
        $this->assertSame(['pending', 'simulated', 'rejected', 'failed'], $response->json('statuses'));
        $response->assertJsonPath('next_cursor', null)->assertJsonPath('export_limit', 10000);
        $this->assertSame($before, $execution->fresh()->getRawOriginal());
        $this->assertDatabaseCount('audit_entries', 0);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
    }

    public function test_date_bounds_are_inclusive_utc_days_and_status_filters_are_applied_before_pagination(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $execution = $this->paper();
        $execution->update(['created_at' => '2026-12-02 00:00:00']);
        $lastDay = $this->paper(['created_at' => '2026-12-03 23:59:59'], $execution);
        $this->paper(['created_at' => '2026-12-01 23:59:59'], $execution);
        $this->paper(['created_at' => '2026-12-04 00:00:00'], $execution);
        $this->paper(['created_at' => '2026-12-03 12:00:00', 'status' => 'rejected'], $execution);

        $response = $this->actingAs(User::findOrFail($execution->user_id))->getJson('/api/v1/execution-reports?date_from=2026-12-02&date_to=2026-12-03&status=simulated')->assertOk();

        $this->assertSame([$lastDay->id, $execution->id], array_column($response->json('data'), 'id'));
        $this->assertSame('simulated', $response->json('filters.status'));
    }

    public function test_cursor_preserves_created_at_order_and_id_ties_without_repeating_rows(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $copy = TerminalCopy::factory()->create();
        $commands = TerminalCommand::factory()->count(52)->create(['terminal_copy_id' => $copy->id, 'status' => 'filled']);
        $older = TerminalCommand::factory()->create(['terminal_copy_id' => $copy->id, 'status' => 'filled', 'created_at' => now()->subDay()]);
        $this->actingAs(User::findOrFail($copy->user_id));

        $first = $this->getJson('/api/v1/execution-reports?source=terminals')->assertOk()->assertJsonCount(50, 'data');
        $second = $this->getJson('/api/v1/execution-reports?source=terminals&cursor='.urlencode($first->json('next_cursor')))->assertOk()
            ->assertJsonCount(3, 'data')->assertJsonPath('next_cursor', null);

        $ids = [...array_column($first->json('data'), 'id'), ...array_column($second->json('data'), 'id')];
        $this->assertSame([...$commands->pluck('id')->reverse()->values()->all(), $older->id], $ids);
        $this->assertCount(53, array_unique($ids));
    }

    public function test_terminal_symbols_are_frozen_and_volumes_remain_requested_lots(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $copy = TerminalCopy::factory()->create(['symbol' => 'EURUSD.m', 'target_symbol' => 'EURUSD.a', 'side' => 'sell']);
        $filled = TerminalCommand::factory()->create(['terminal_copy_id' => $copy->id, 'status' => 'filled', 'requested_volume_micros' => 125000]);
        TerminalCommand::factory()->create(['terminal_copy_id' => $copy->id, 'status' => 'rejected', 'requested_volume_micros' => 900000]);
        CopyRule::whereKey($copy->copy_rule_id)->update(['symbol_mappings' => ['EURUSD' => ['master' => 'EURUSD.new', 'follower' => 'EURUSD.other']]]);

        $row = $this->actingAs(User::findOrFail($copy->user_id))->getJson('/api/v1/execution-reports?source=terminals&status=filled')->assertOk()
            ->assertJsonCount(1, 'data')->json('data.0');

        $this->assertSame($filled->id, $row['id']);
        $this->assertSame('EURUSD.m', $row['source_symbol']);
        $this->assertSame('EURUSD.a', $row['target_symbol']);
        $this->assertSame('sell', $row['side']);
        $this->assertSame('0.125000', $row['volume']);
        $this->assertSame('lots', $row['volume_unit']);
    }

    public function test_ctrader_volumes_use_broker_units_and_unknown_legacy_side_is_not_invented(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $copy = CTraderCopy::factory()->create(['symbol' => 'EURUSD.m', 'target_symbol' => 'EURUSD.a', 'source_side' => 1]);
        $open = CTraderCommand::factory()->create(['ctrader_copy_id' => $copy->id, 'status' => 'filled', 'requested_volume' => 1500123]);
        $amend = CTraderCommand::factory()->create(['ctrader_copy_id' => $copy->id, 'kind' => 'amend', 'status' => 'filled', 'requested_volume' => 0]);

        $response = $this->actingAs(User::findOrFail($copy->user_id))->getJson('/api/v1/execution-reports?source=ctrader')->assertOk();
        $rows = collect($response->json('data'))->keyBy('id');

        $this->assertSame('15001.23', $rows[$open->id]['volume']);
        $this->assertSame('broker_units', $rows[$open->id]['volume_unit']);
        $this->assertSame('buy', $rows[$open->id]['side']);
        $this->assertSame('EURUSD.a', $rows[$open->id]['target_symbol']);
        $this->assertNull($rows[$amend->id]['volume']);
        $copy->update(['target_symbol' => null, 'source_side' => null]);

        $this->getJson('/api/v1/execution-reports?source=ctrader')->assertOk()
            ->assertJsonPath('data.0.target_symbol', 'EURUSD.m')->assertJsonPath('data.0.side', null);
    }

    public function test_a_not_calculated_paper_volume_is_null_and_a_csv_uses_the_same_columns_and_units(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $execution = $this->paper(['volume_micros' => 0, 'status' => 'rejected']);
        $this->actingAs(User::findOrFail($execution->user_id));
        $this->getJson('/api/v1/execution-reports')->assertOk()->assertJsonPath('data.0.volume', null);

        $response = $this->getJson('/api/v1/execution-reports/export?date_from=2026-12-01&date_to=2026-12-04')->assertOk()
            ->assertDownload('duplikat-paper-2026-12-01-2026-12-04.csv')->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Referrer-Policy', 'no-referrer');

        $content = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, substr($content, 3));
        rewind($stream);
        $this->assertSame(['id', 'source', 'occurred_at', 'rule_id', 'action', 'status', 'master_name', 'follower_name', 'source_symbol', 'target_symbol', 'side', 'volume', 'volume_unit'], fgetcsv($stream, escape: ''));
        $row = fgetcsv($stream, escape: '');
        fclose($stream);
        $this->assertSame('rejected', $row[5]);
        $this->assertSame('', $row[11]);
        $this->assertSame('lots', $row[12]);
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_and_malformed_cursors_return_422(array $filters, string $field): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));

        $this->actingAs(User::factory()->create())->getJson('/api/v1/execution-reports?'.http_build_query($filters))->assertUnprocessable()
            ->assertJsonValidationErrors($field);
    }

    public static function invalidFilters(): array
    {
        $date = '2026-12-02 10:00:00';

        return [
            'unsupported_source' => [['source' => 'live'], 'source'],
            'array_source' => [['source' => ['paper']], 'source'],
            'wrong_source_status' => [['status' => 'filled'], 'status'],
            'terminal_wrong_status' => [['source' => 'terminals', 'status' => 'pending'], 'status'],
            'invalid_calendar_date' => [['date_from' => '2026-02-30'], 'date_from'],
            'more_than_31_days' => [['date_from' => '2026-12-01', 'date_to' => '2027-01-01'], 'date_to'],
            'reverse_dates' => [['date_from' => '2026-12-03', 'date_to' => '2026-12-02'], 'date_to'],
            'garbage_cursor' => [['cursor' => 'not-a-cursor'], 'cursor'],
            'cursor_missing_date' => [['cursor' => (new Cursor(['id' => 1]))->encode()], 'cursor'],
            'cursor_invalid_date' => [['cursor' => (new Cursor(['id' => 1, 'occurred_at' => '2026-02-30 10:00:00']))->encode()], 'cursor'],
            'cursor_invalid_id' => [['cursor' => (new Cursor(['id' => ['invalid'], 'occurred_at' => $date]))->encode()], 'cursor'],
            'cursor_zero_id' => [['cursor' => (new Cursor(['id' => 0, 'occurred_at' => $date]))->encode()], 'cursor'],
            'cursor_reverse_direction' => [['cursor' => (new Cursor(['id' => 1, 'occurred_at' => $date], false))->encode()], 'cursor'],
        ];
    }

    public function test_an_export_cannot_be_restricted_to_a_pagination_cursor(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/v1/execution-reports/export?cursor='.(new Cursor(['id' => 1, 'occurred_at' => '2026-12-01 10:00:00']))->encode())
            ->assertUnprocessable()->assertJsonValidationErrors('cursor');
    }

    public function test_a_paper_event_owned_by_another_user_is_not_exposed_through_an_owned_execution(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $execution = $this->paper();
        TradeEvent::whereKey($execution->trade_event_id)->update(['user_id' => User::factory()->create()->id]);

        $this->actingAs(User::findOrFail($execution->user_id))->getJson('/api/v1/execution-reports')->assertOk()->assertJsonPath('data', []);
    }

    /** @param array<string, mixed> $changes */
    private function paper(array $changes = [], ?CopyExecution $previous = null): CopyExecution
    {
        if ($previous === null) {
            $owner = User::factory()->create();
            $master = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Master paper', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'master']);
            $follower = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Follower paper', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'follower']);
            $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'symbols' => ['EURUSD']]);
        } else {
            $rule = CopyRule::findOrFail($previous->copy_rule_id);
        }
        $event = TradeEvent::create(['user_id' => $rule->user_id, 'master_account_id' => $rule->master_account_id,
            'event_id' => (string) Str::uuid(), 'payload_hash' => hash('sha256', Str::random()), 'position_ref' => (string) Str::uuid(),
            'kind' => 'open', 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 250000]);

        return CopyExecution::create(['user_id' => $rule->user_id, 'copy_rule_id' => $rule->id, 'trade_event_id' => $event->id,
            'status' => 'simulated', 'volume_micros' => 250000, ...$changes])->refresh();
    }
}
