<?php

namespace Tests\Feature;

use App\Models\FinancialDeal;
use App\Models\TerminalCopy;
use App\Models\TerminalLink;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\FinancialLedger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EconomicReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-09T12:00:00Z'));
        Http::preventStrayRequests();
    }

    public function test_reporting_requires_a_current_session_and_cannot_import_user_supplied_profit(): void
    {
        foreach (['summary', 'deals', 'export'] as $path) {
            $this->getJson('/api/v1/economic-reports/'.$path)->assertUnauthorized();
        }
        $owner = User::factory()->create();
        $this->actingAs($owner)->withSession(['auth.version' => 0])->getJson('/api/v1/economic-reports/summary')->assertOk();
        $this->postJson('/api/v1/economic-reports/deals', ['gross_profit' => '999'])->assertMethodNotAllowed();
        $owner->forceFill(['auth_version' => 1])->save();
        $this->actingAs($owner->fresh())->getJson('/api/v1/economic-reports/summary')->assertUnauthorized();
        $this->assertDatabaseCount('financial_deals', 0);
    }

    public function test_economic_totals_keep_cash_movements_currencies_and_daily_drawdown_separate(): void
    {
        $account = TerminalLink::factory()->online()->create()->account;
        $owner = User::findOrFail($account->user_id);
        $usd = TerminalLink::factory()->online()->create(['user_id' => $owner->id])->account;
        $usd->update(['currency' => 'USD']);
        $ledger = app(FinancialLedger::class);
        $ledger->ingest($account, 'mt5', [
            $this->deal('gain', ['occurred_at' => '2026-12-02T10:00:00Z', 'gross_profit' => '100', 'commission' => '-2', 'swap' => '-1', 'fee' => '-0.5']),
            $this->deal('loss', ['gross_profit' => '-40', 'commission' => '-1']),
            $this->deal('open', ['kind' => 'open', 'gross_profit' => '0', 'commission' => '-0.75']),
            $this->deal('deposit', ['kind' => 'cashflow', 'gross_profit' => '0', 'commission' => '0', 'cashflow' => '1000']),
        ]);
        $ledger->ingest($usd->fresh(), 'mt5', [$this->deal('usd', ['currency' => 'USD', 'gross_profit' => '7', 'commission' => '0'])]);
        foreach ([$account, $usd->fresh()] as $selected) {
            $ledger->coverage($selected, 'mt5', '2026-12-01T00:00:00Z', '2026-12-03T23:59:59.999Z', true, 'complete');
        }

        $response = $this->actingAs($owner)->getJson('/api/v1/economic-reports/summary?date_from=2026-12-01&date_to=2026-12-03')->assertOk();
        $eur = $response->json('currencies.0');
        $this->assertSame('EUR', $eur['currency']);
        $this->assertSame('60.00000000', $eur['gross_profit']);
        $this->assertSame('-3.75000000', $eur['commission']);
        $this->assertSame('54.75000000', $eur['net_profit']);
        $this->assertSame('1000.00000000', $eur['cashflow']);
        $this->assertSame('50.00', $eur['win_rate']);
        $this->assertSame('2.50000000', $eur['profit_factor']);
        $this->assertSame('41.75000000', $eur['max_drawdown']);
        $this->assertSame(['96.50000000', '54.75000000'], array_column($eur['curve'], 'cumulative_net_profit'));
        $response->assertJsonPath('currencies.1.currency', 'USD')->assertJsonPath('currencies.1.net_profit', '7.00000000')->assertJsonPath('coverage_complete', true);
        $this->assertCount(2, $response->json('account_results'));
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('audit_entries', 0);
        Http::assertNothingSent();
    }

    public function test_missing_costs_and_conflicts_never_become_certified_net_profit(): void
    {
        $account = TerminalLink::factory()->online()->create()->account;
        $ledger = app(FinancialLedger::class);
        $ledger->ingest($account, 'mt5', [$this->deal('incomplete', ['costs_complete' => false])]);
        $owner = User::findOrFail($account->user_id);
        $response = $this->actingAs($owner)->getJson('/api/v1/economic-reports/summary')->assertOk();
        $response->assertJsonPath('currencies.0.net_profit', null)->assertJsonPath('currencies.0.commission', null)
            ->assertJsonPath('currencies.0.observed_net_profit', '9.00000000')->assertJsonPath('currencies.0.curve.0.cumulative_net_profit', null)
            ->assertJsonPath('currencies.0.max_drawdown', null)->assertJsonPath('coverage_complete', false);

        $ledger->ingest($account, 'mt5', [$this->deal('incomplete', ['gross_profit' => '999'])]);
        $this->getJson('/api/v1/economic-reports/summary')->assertOk()->assertJsonPath('currencies.0.conflict_deals', 1)
            ->assertJsonPath('currencies.0.gross_profit', null)->assertJsonPath('currencies.0.net_profit', null);
        $this->getJson('/api/v1/economic-reports/deals')->assertOk()->assertJsonPath('data.0.conflicted', true)->assertJsonPath('data.0.net_profit', null);
    }

    public function test_filters_and_cursor_remain_tenant_scoped_with_duplicate_timestamps(): void
    {
        $first = FinancialDeal::factory()->create();
        $other = FinancialDeal::factory()->create();
        $rows = [];
        for ($i = 0; $i < 52; $i++) {
            $rows[] = $this->deal('row-'.$i);
        }
        $account = TradingAccount::findOrFail($first->trading_account_id);
        app(FinancialLedger::class)->ingest($account, 'mt5', $rows);
        $owner = User::findOrFail($first->user_id);
        $one = $this->actingAs($owner)->getJson('/api/v1/economic-reports/deals?symbol=EURUSD')->assertOk();
        $two = $this->getJson('/api/v1/economic-reports/deals?symbol=EURUSD&cursor='.$one->json('next_cursor'))->assertOk();
        $ids = [...array_column($one->json('data'), 'id'), ...array_column($two->json('data'), 'id')];
        $this->assertCount(53, $ids);
        $this->assertCount(53, array_unique($ids));
        $this->assertNotContains($other->id, $ids);
        $this->getJson('/api/v1/economic-reports/summary?account_id='.$other->trading_account_id)->assertNotFound();
        $this->getJson('/api/v1/economic-reports/deals?currency=USD')->assertOk()->assertJsonPath('data', []);
        $one->assertDontSee('content_hash')->assertDontSee('position_ref')->assertDontSee('token');
    }

    public function test_rule_scope_requires_persisted_attribution_and_rechecks_related_owners(): void
    {
        $copy = TerminalCopy::factory()->create(['follower_position_ref' => 'position-1']);
        $account = TradingAccount::findOrFail($copy->rule->follower_account_id);
        app(FinancialLedger::class)->ingest($account, 'mt5', [$this->deal('copy'), $this->deal('manual', ['position_ref' => 'manual'])]);
        $owner = User::findOrFail($copy->user_id);
        $this->actingAs($owner)->getJson('/api/v1/economic-reports/deals?rule_id='.$copy->copy_rule_id)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attribution', 'copied');
        $other = TerminalCopy::factory()->create();
        DB::table('financial_deals')->where('external_id', 'copy')->update(['copy_rule_id' => $other->copy_rule_id]);
        $this->getJson('/api/v1/economic-reports/deals')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.external_id', 'manual');
        $this->getJson('/api/v1/economic-reports/deals?rule_id='.$other->copy_rule_id)->assertNotFound();
    }

    public function test_request_rejects_bad_periods_unknown_filters_and_malformed_cursors(): void
    {
        $this->actingAs(User::factory()->create());
        foreach (['date_from=2026-12-03&date_to=2026-12-01', 'date_from=2024-01-01&date_to=2025-01-01',
            'date_to=2027-01-01', 'source=paper', 'currency=eur', 'account_id=true', 'cursor=invalid'] as $query) {
            $this->getJson('/api/v1/economic-reports/deals?'.$query)->assertUnprocessable();
        }
        $this->getJson('/api/v1/economic-reports/summary?cursor=abc')->assertUnprocessable();
    }

    public function test_csv_escapes_spreadsheet_formulas_and_exports_only_public_filtered_rows(): void
    {
        $row = FinancialDeal::factory()->create();
        TradingAccount::findOrFail($row->trading_account_id)->update(['name' => '=HYPERLINK("x")']);
        $response = $this->actingAs(User::findOrFail($row->user_id))->get('/api/v1/economic-reports/export?account_id='.$row->trading_account_id)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $contents = $response->streamedContent();
        $this->assertStringContainsString('duplikat-economic-report-', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString("\t=HYPERLINK", $contents);
        $this->assertStringNotContainsString('content_hash', $contents);
        $this->assertStringContainsString('net_profit', $contents);
    }

    public function test_csv_and_summary_refuse_large_results_without_silent_truncation(): void
    {
        $first = FinancialDeal::factory()->create();
        $template = (array) DB::table('financial_deals')->where('id', $first->id)->first();
        unset($template['id']);
        for ($offset = 0; $offset < 20000; $offset += 500) {
            $rows = [];
            for ($i = $offset; $i < $offset + 500; $i++) {
                $rows[] = [...$template, 'external_id' => 'bulk-'.$i];
            }
            DB::table('financial_deals')->insert($rows);
        }
        $this->actingAs(User::findOrFail($first->user_id))->getJson('/api/v1/economic-reports/export')->assertUnprocessable()->assertJsonValidationErrors('export');
        $this->getJson('/api/v1/economic-reports/summary')->assertUnprocessable()->assertJsonValidationErrors('report');
    }

    public function test_snapshots_and_coverage_show_observation_time_and_detect_missing_windows(): void
    {
        $account = TerminalLink::factory()->online()->create()->account;
        $ledger = app(FinancialLedger::class);
        $ledger->coverage($account, 'mt5', '2026-12-01T00:00:00Z', '2026-12-02T23:59:59.999Z', true, 'complete',
            ['balance' => '100', 'equity' => '99.12', 'unrealized_pnl' => '-0.88', 'currency' => 'EUR', 'observed_at' => '2026-12-09T11:58:00Z']);
        $ledger->coverage($account, 'mt5', '2026-12-03T00:00:00Z', '2026-12-03T23:59:59.999Z', false, 'missing_cost_components');
        $response = $this->actingAs(User::findOrFail($account->user_id))->getJson('/api/v1/economic-reports/summary?date_from=2026-12-01&date_to=2026-12-03')->assertOk();
        $response->assertJsonPath('accounts.0.snapshot.equity', '99.12000000')->assertJsonPath('accounts.0.snapshot.stale', true)
            ->assertJsonPath('accounts.0.coverage_complete', false)->assertJsonPath('currencies', []);
    }

    public function test_new_complete_subwindows_replace_old_incomplete_proof_and_later_failure_invalidates_only_its_range(): void
    {
        $account = TerminalLink::factory()->online()->create()->account;
        $ledger = app(FinancialLedger::class);
        $ledger->coverage($account, 'mt5', '2026-12-01T00:00:00Z', '2026-12-03T23:59:59.999Z', false, 'budget_exhausted');
        $ledger->coverage($account, 'mt5', '2026-12-01T00:00:00Z', '2026-12-02T23:59:59.999Z', true, 'complete');
        $ledger->coverage($account, 'mt5', '2026-12-03T00:00:00Z', '2026-12-03T23:59:59.999Z', true, 'complete');
        $path = '/api/v1/economic-reports/summary?date_from=2026-12-01&date_to=2026-12-03';
        $this->actingAs(User::findOrFail($account->user_id))->getJson($path)->assertOk()->assertJsonPath('coverage_complete', true);

        $ledger->coverage($account, 'mt5', '2026-12-02T12:00:00Z', '2026-12-02T13:00:00Z', false, 'late_history_change');
        $this->getJson($path)->assertOk()->assertJsonPath('coverage_complete', false);
        $this->getJson('/api/v1/economic-reports/summary?date_from=2026-12-03&date_to=2026-12-03')->assertOk()->assertJsonPath('coverage_complete', true);
        $ledger->coverage($account, 'mt5', '2026-12-02T12:00:00Z', '2026-12-02T13:00:00Z', true, 'complete');
        $this->getJson($path)->assertOk()->assertJsonPath('coverage_complete', true);
        $this->assertSame(5, (int) DB::table('financial_sync_windows')->max('evidence_version'));
    }

    public function test_a_conflicting_fill_invalidates_the_entire_daily_net_and_gross_but_preserves_the_observed_partial(): void
    {
        $account = TerminalLink::factory()->online()->create()->account;
        $ledger = app(FinancialLedger::class);
        $ledger->ingest($account, 'mt5', [$this->deal('valid'), $this->deal('conflict')]);
        $ledger->ingest($account, 'mt5', [$this->deal('conflict', ['gross_profit' => '20'])]);
        $this->actingAs(User::findOrFail($account->user_id))->getJson('/api/v1/economic-reports/summary')->assertOk()
            ->assertJsonPath('currencies.0.curve.0.net_profit', null)->assertJsonPath('currencies.0.curve.0.gross_profit', null)
            ->assertJsonPath('currencies.0.curve.0.observed_net_profit', '9.00000000');
    }

    public function test_large_decimals_remain_exact_through_storage_aggregation_and_json(): void
    {
        $account = TerminalLink::factory()->online()->create()->account;
        app(FinancialLedger::class)->ingest($account, 'mt5', [$this->deal('large', ['gross_profit' => '9007199254740993.12345678', 'swap' => '-0.5'])]);
        $this->actingAs(User::findOrFail($account->user_id))->getJson('/api/v1/economic-reports/summary')->assertOk()
            ->assertJsonPath('currencies.0.gross_profit', '9007199254740993.12345678')->assertJsonPath('currencies.0.net_profit', '9007199254740991.62345678');
    }

    public function test_repeated_overlapping_scans_compact_coverage_without_losing_old_proof(): void
    {
        $account = TerminalLink::factory()->online()->create()->account;
        $ledger = app(FinancialLedger::class);
        for ($minute = 0; $minute < 20; $minute++) {
            $from = CarbonImmutable::parse('2026-12-01T00:00:00Z')->addMinutes($minute)->toISOString();
            $to = CarbonImmutable::parse('2026-12-03T23:59:59.999Z')->addMinutes($minute)->toISOString();
            $ledger->coverage($account, 'mt5', $from, $to, true, 'complete');
        }
        $this->assertDatabaseCount('financial_sync_windows', 1);
        $this->assertSame(20, (int) DB::table('financial_sync_windows')->value('evidence_version'));
        $this->actingAs(User::findOrFail($account->user_id))->getJson('/api/v1/economic-reports/summary?date_from=2026-12-01&date_to=2026-12-03')
            ->assertOk()->assertJsonPath('coverage_complete', true);
    }

    public function test_non_trading_economic_adjustments_do_not_inflate_or_reduce_gross_trading_profit(): void
    {
        $account = TerminalLink::factory()->online()->create()->account;
        app(FinancialLedger::class)->ingest($account, 'mt5', [$this->deal('trade'),
            $this->deal('tax', ['kind' => 'adjustment', 'gross_profit' => '-2', 'commission' => '0']),
            $this->deal('interest', ['kind' => 'adjustment', 'gross_profit' => '0.5', 'commission' => '0'])]);
        $this->actingAs(User::findOrFail($account->user_id))->getJson('/api/v1/economic-reports/summary')->assertOk()
            ->assertJsonPath('currencies.0.gross_profit', '10.00000000')->assertJsonPath('currencies.0.adjustments', '-1.50000000')
            ->assertJsonPath('currencies.0.net_profit', '7.50000000')->assertJsonPath('currencies.0.closed_deals', 1)
            ->assertJsonPath('currencies.0.curve.0.adjustments', '-1.50000000');
    }

    private function deal(string $id, array $changes = []): array
    {
        return [...['external_id' => $id, 'occurred_at' => '2026-12-03T10:00:00Z', 'kind' => 'close', 'basis' => 'deal_cashflow',
            'position_ref' => 'position-1', 'order_ref' => null, 'symbol' => 'EURUSD', 'side' => 'sell', 'volume' => '0.1', 'volume_unit' => 'lots',
            'price' => '1.1200', 'currency' => 'EUR', 'gross_profit' => '10', 'commission' => '-1', 'swap' => '0', 'fee' => '0',
            'cashflow' => '0', 'costs_complete' => true], ...$changes];
    }
}
