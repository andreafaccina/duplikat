<?php

namespace Tests\Feature;

use App\Models\TerminalLink;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\FinancialLedger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EconomicEquityReportTest extends TestCase
{
    use RefreshDatabase;

    private function account(): TradingAccount
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10T12:00:00Z'));

        return TerminalLink::factory()->online()->create()->account;
    }

    private function observation(TradingAccount $account, string $time, string $equity): void
    {
        app(FinancialLedger::class)->coverage($account, $account->platform, '2026-11-30T23:59:55Z', '2026-12-04T00:00:05Z', true, 'complete',
            ['currency' => $account->currency, 'observed_at' => $time, 'balance' => $equity, 'equity' => $equity, 'unrealized_pnl' => '0']);
    }

    private function url(TradingAccount $account, array $changes = []): string
    {
        return '/api/v1/economic-reports/equity?'.http_build_query(array_replace(['account_id' => $account->id, 'date_from' => '2026-12-01', 'date_to' => '2026-12-03'], $changes));
    }

    private function deal(string $id, array $changes = []): array
    {
        return array_replace(['external_id' => $id, 'occurred_at' => '2026-12-02T12:00:00Z', 'kind' => 'close', 'basis' => 'deal_cashflow',
            'position_ref' => 'position-1', 'order_ref' => null, 'symbol' => 'EURUSD', 'side' => 'buy', 'volume' => '0.1', 'volume_unit' => 'lots',
            'price' => '1.1', 'currency' => 'EUR', 'gross_profit' => '10', 'commission' => '-1', 'swap' => '0', 'fee' => '0', 'cashflow' => '0', 'costs_complete' => true], $changes);
    }

    public function test_equity_is_session_and_tenant_scoped_and_never_accepts_browser_profit(): void
    {
        $account = $this->account();
        $this->getJson($this->url($account))->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson($this->url($account))->assertNotFound();
        $owner = User::findOrFail($account->user_id);
        $this->actingAs($owner)->postJson('/api/v1/economic-reports/equity', ['account_id' => $account->id, 'equity' => '999'])->assertMethodNotAllowed();
        $owner->forceFill(['auth_version' => 1])->save();
        $this->actingAs($owner->fresh())->withSession(['auth.version' => 0])->getJson($this->url($account))->assertUnauthorized();
    }

    public function test_daily_observed_equity_and_return_use_exact_strings_without_interpolation_or_side_effects(): void
    {
        $account = $this->account();
        $this->observation($account, '2026-12-01T09:00:00Z', '90');
        $this->observation($account, '2026-12-01T10:00:00Z', '100');
        $this->observation($account, '2026-12-03T10:00:00Z', '112.12345678');
        Http::preventStrayRequests();

        $response = $this->actingAs(User::findOrFail($account->user_id))->getJson($this->url($account))->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $response->assertJsonCount(2, 'series')->assertJsonPath('series.0.date', '2026-12-01')->assertJsonPath('series.0.equity', '100.00000000')
            ->assertJsonPath('series.1.date', '2026-12-03')->assertJsonPath('series.1.equity', '112.12345678')
            ->assertJsonPath('sampling.interpolated', false)->assertJsonPath('twr.state', 'calculated')->assertJsonPath('twr.percent', '12.12345678')
            ->assertJsonPath('calculation_period.from', '2026-12-01T10:00:00.000000Z')->assertJsonPath('calculation_period.to', '2026-12-03T10:00:00.000000Z')
            ->assertJsonPath('coverage.complete', true)->assertJsonPath('observed_drawdown.amount', '0.00000000')->assertDontSee('content_hash')->assertDontSee('token');
        $this->assertDatabaseCount('financial_equity_snapshots', 3);
        foreach (['terminal_commands', 'terminal_netting_commands', 'trade_events', 'copy_executions', 'billing_usages', 'jobs', 'audit_entries'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Http::assertNothingSent();
    }

    public function test_sparse_equity_history_does_not_make_missing_financial_coverage_complete(): void
    {
        $account = $this->account();
        $this->observation($account, '2026-12-01T10:00:00Z', '100');
        $this->observation($account, '2026-12-03T10:00:00Z', '120');
        app(FinancialLedger::class)->coverage($account, 'mt5', '2026-12-02T00:00:00Z', '2026-12-02T23:59:59.999Z', false, 'history_changed');
        $this->actingAs(User::findOrFail($account->user_id))->getJson($this->url($account))->assertOk()
            ->assertJsonCount(2, 'series')->assertJsonPath('twr.state', 'unavailable')->assertJsonPath('twr.reason', 'coverage_incomplete')
            ->assertJsonPath('twr.percent', null)->assertJsonPath('coverage.complete', false)->assertJsonPath('observed_drawdown.amount', null);
        app(FinancialLedger::class)->coverage($account, 'mt5', '2026-12-02T00:00:00Z', '2026-12-02T23:59:59.999Z', true, 'complete');
        $this->getJson($this->url($account))->assertOk()->assertJsonPath('twr.percent', '20.00000000');
    }

    public function test_individual_capital_flows_block_return_even_when_their_sum_is_zero(): void
    {
        $account = $this->account();
        $this->observation($account, '2026-12-01T10:00:00Z', '100');
        $this->observation($account, '2026-12-03T10:00:00Z', '120');
        app(FinancialLedger::class)->ingest($account, 'mt5', [$this->deal('deposit', ['kind' => 'cashflow', 'gross_profit' => '0', 'commission' => '0', 'cashflow' => '100']),
            $this->deal('withdrawal', ['kind' => 'cashflow', 'gross_profit' => '0', 'commission' => '0', 'cashflow' => '-100'])]);
        $this->actingAs(User::findOrFail($account->user_id))->getJson($this->url($account))->assertOk()->assertJsonPath('coverage.complete', true)
            ->assertJsonPath('twr.reason', 'cashflow_boundary_unavailable')->assertJsonPath('twr.percent', null);
    }

    public function test_conflicts_and_unverified_costs_prevent_certified_return(): void
    {
        $account = $this->account();
        $this->observation($account, '2026-12-01T10:00:00Z', '100');
        $this->observation($account, '2026-12-03T10:00:00Z', '120');
        $ledger = app(FinancialLedger::class);
        $ledger->ingest($account, 'mt5', [$this->deal('partial', ['costs_complete' => false])]);
        $this->actingAs(User::findOrFail($account->user_id))->getJson($this->url($account))->assertOk()->assertJsonPath('twr.reason', 'costs_incomplete')->assertJsonPath('twr.percent', null);
        $ledger->ingest($account, 'mt5', [$this->deal('partial', ['gross_profit' => '999'])]);
        $this->getJson($this->url($account))->assertOk()->assertJsonPath('twr.reason', 'ledger_conflict')->assertJsonPath('twr.percent', null);
    }

    public function test_currencies_never_mix_and_persisted_history_remains_readable_with_live_off(): void
    {
        $account = $this->account();
        $this->observation($account, '2026-12-01T10:00:00Z', '100');
        $account->update(['currency' => 'USD']);
        $this->observation($account->fresh(), '2026-12-03T10:00:00Z', '120');
        $this->actingAs(User::findOrFail($account->user_id))->getJson($this->url($account))->assertOk()->assertJsonPath('account.currency', 'USD')
            ->assertJsonPath('twr.reason', 'currency_mismatch')->assertJsonCount(1, 'series')->assertJsonPath('twr.percent', null);
        $account->update(['currency' => 'EUR', 'mode' => 'terminal_live']);
        config(['trading.live_enabled' => false]);
        $this->getJson($this->url($account))->assertOk()->assertJsonPath('account.currency', 'EUR')->assertJsonPath('twr.reason', 'currency_mismatch');
    }

    public function test_huge_equity_preserves_subcent_drawdown_and_foreign_evidence_cannot_cover_a_gap(): void
    {
        $account = $this->account();
        $this->observation($account, '2026-12-01T10:00:00Z', '9007199254740993.00000001');
        $this->observation($account, '2026-12-02T10:00:00Z', '9007199254740993.00000000');
        $this->observation($account, '2026-12-03T10:00:00Z', '9007199254740993.00000002');
        $this->actingAs(User::findOrFail($account->user_id))->getJson($this->url($account))->assertOk()
            ->assertJsonPath('series.0.equity', '9007199254740993.00000001')->assertJsonPath('observed_drawdown.amount', '0.00000001')
            ->assertJsonPath('twr.percent', '0.00000000');
        $foreign = TerminalLink::factory()->online()->create()->account;
        DB::table('financial_sync_windows')->where('trading_account_id', $account->id)->update(['user_id' => $foreign->user_id]);
        $this->getJson($this->url($account))->assertOk()->assertJsonPath('twr.reason', 'coverage_incomplete');
    }

    public function test_a_proven_live_history_remains_readable_when_order_execution_is_disabled(): void
    {
        $account = $this->account();
        $this->observation($account, '2026-12-01T10:00:00Z', '100');
        $this->observation($account, '2026-12-03T10:00:00Z', '105');
        $account->update(['mode' => 'terminal_live']);
        config(['trading.live_enabled' => false]);
        $this->actingAs(User::findOrFail($account->user_id))->getJson($this->url($account))->assertOk()
            ->assertJsonPath('twr.state', 'calculated')->assertJsonPath('twr.percent', '5.00000000');
    }

    public function test_cashflow_absence_requires_coverage_of_whole_boundary_days_and_the_operational_guard(): void
    {
        $account = $this->account();
        $this->observation($account, '2026-12-01T10:00:00Z', '100');
        $this->observation($account, '2026-12-03T10:00:00Z', '105');
        $this->actingAs(User::findOrFail($account->user_id))->getJson($this->url($account))->assertOk()
            ->assertJsonPath('cashflow_check_period.from', '2026-11-30T23:59:55.000000Z')
            ->assertJsonPath('cashflow_check_period.to', '2026-12-04T00:00:04.999000Z')->assertJsonPath('cashflow_check_period.guard_seconds', 5);
        DB::table('financial_sync_windows')->where('trading_account_id', $account->id)->update([
            'from_ms' => CarbonImmutable::parse('2026-12-01T10:00:00Z')->getTimestampMs(),
            'to_ms' => CarbonImmutable::parse('2026-12-03T10:00:00Z')->getTimestampMs(),
        ]);
        $this->getJson($this->url($account))->assertOk()->assertJsonPath('coverage.complete', false)->assertJsonPath('twr.reason', 'coverage_incomplete')->assertJsonPath('twr.percent', null);
    }

    #[DataProvider('badSnapshotProofs')]
    public function test_invalid_snapshot_proofs_are_not_used_as_a_replacement_baseline(string $field, string $value, string $reason): void
    {
        $account = $this->account();
        $this->observation($account, '2026-12-01T10:00:00Z', '100');
        $this->observation($account, '2026-12-03T10:00:00Z', '105');
        DB::table('financial_equity_snapshots')->where('trading_account_id', $account->id)->orderBy('id')->limit(1)->update([$field => $value]);
        $this->actingAs(User::findOrFail($account->user_id))->getJson($this->url($account))->assertOk()
            ->assertJsonPath('twr.reason', $reason)->assertJsonPath('twr.percent', null)->assertJsonPath('observed_drawdown.amount', null);
    }

    public static function badSnapshotProofs(): array
    {
        return [['source', 'ctrader', 'source_mismatch'], ['equity', '1e3', 'invalid_snapshot']];
    }

    public function test_coverage_limits_fail_closed_without_removing_observed_samples(): void
    {
        $account = $this->account();
        $this->observation($account, '2026-12-01T10:00:00Z', '100');
        $this->observation($account, '2026-12-03T10:00:00Z', '105');
        $first = CarbonImmutable::parse('2026-12-01T10:00:00Z')->getTimestampMs();
        $last = CarbonImmutable::parse('2026-12-03T10:00:00Z')->getTimestampMs();
        $rows = [];
        for ($index = 1; $index <= 5001; $index++) {
            $rows[] = ['user_id' => $account->user_id, 'trading_account_id' => $account->id, 'source' => 'mt5', 'from_ms' => $first + $index,
                'to_ms' => $last, 'complete' => true, 'reason' => 'complete', 'evidence_version' => $index + 10, 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('financial_sync_windows')->insert($chunk);
        }
        $this->actingAs(User::findOrFail($account->user_id))->getJson($this->url($account))->assertOk()->assertJsonCount(2, 'series')
            ->assertJsonPath('coverage.limited', true)->assertJsonPath('twr.reason', 'coverage_limit')->assertJsonPath('twr.percent', null);
    }

    #[DataProvider('boundaryCashflows')]
    public function test_cashflow_boundary_timestamps_cannot_be_assumed_to_be_before_or_after_a_valuation(string $timestamp, bool $blocked): void
    {
        $account = $this->account();
        $this->observation($account, '2026-12-01T10:00:00Z', '100');
        $this->observation($account, '2026-12-03T10:00:00Z', '105');
        app(FinancialLedger::class)->ingest($account, 'mt5', [$this->deal('boundary', ['occurred_at' => $timestamp, 'kind' => 'cashflow', 'gross_profit' => '0', 'commission' => '0', 'cashflow' => '100'])]);
        $response = $this->actingAs(User::findOrFail($account->user_id))->getJson($this->url($account))->assertOk();
        $response->assertJsonPath('twr.state', $blocked ? 'unavailable' : 'calculated')->assertJsonPath('twr.percent', $blocked ? null : '5.00000000');
    }

    public static function boundaryCashflows(): array
    {
        return [['2026-12-01T10:00:00Z', true], ['2026-12-03T10:00:00Z', true], ['2026-12-01T09:59:59.999Z', true], ['2026-12-03T10:00:00.001Z', true],
            ['2026-12-03T20:00:00Z', true], ['2026-11-30T23:59:54.999Z', false], ['2026-12-04T00:00:05Z', false]];
    }

    #[DataProvider('missingBaselines')]
    public function test_missing_or_non_positive_valuations_do_not_fabricate_zero_return(array $equities, string $reason): void
    {
        $account = $this->account();
        foreach ($equities as $index => $equity) {
            $this->observation($account, '2026-12-0'.($index + 1).'T10:00:00Z', $equity);
        }
        $this->actingAs(User::findOrFail($account->user_id))->getJson($this->url($account))->assertOk()->assertJsonPath('twr.reason', $reason)->assertJsonPath('twr.percent', null);
    }

    public static function missingBaselines(): array
    {
        return [[[], 'no_snapshots'], [['100'], 'insufficient_snapshots'], [['0', '100'], 'non_positive_equity'], [['100', '-1'], 'non_positive_equity']];
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_or_unrelated_filters_are_rejected(array $changes, string $field): void
    {
        $account = $this->account();
        $this->actingAs(User::findOrFail($account->user_id))->getJson($this->url($account, $changes))->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public static function invalidFilters(): array
    {
        return [[['date_to' => '2026-12-11'], 'date_to'], [['date_from' => '2025-01-01'], 'date_to'], [['date_from' => '2026-12-04'], 'date_to'],
            [['date_from' => '2026-02-30'], 'date_from'], [['rule_id' => 1], 'request'], [['scope' => 'copied'], 'request'], [['account_id' => '1.5'], 'account_id']];
    }
}
