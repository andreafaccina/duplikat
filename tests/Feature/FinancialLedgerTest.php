<?php

namespace Tests\Feature;

use App\Models\TerminalCopy;
use App\Models\TerminalLink;
use App\Models\TradingAccount;
use App\Services\FinancialLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FinancialLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_exact_amounts_and_normalized_replays_do_not_duplicate_history(): void
    {
        $account = TerminalLink::factory()->online()->create()->account;
        $row = $this->deal(['gross_profit' => '9007199254740993.12345678']);
        $ledger = app(FinancialLedger::class);

        $this->assertSame(['inserted' => 1, 'replayed' => 0, 'revised' => 0, 'conflicts' => 0], $ledger->ingest($account, 'mt5', [$row]));
        $row['commission'] = '-01.000';
        $this->assertSame(1, $ledger->ingest($account, 'mt5', [$row])['replayed']);
        $this->assertDatabaseCount('financial_deals', 1);
        $this->assertDatabaseHas('financial_deals', ['gross_profit' => '9007199254740993.12345678', 'commission' => '-1.00000000']);
    }

    public function test_conflicting_unversioned_broker_data_is_quarantined_without_overwriting_profit(): void
    {
        $account = TerminalLink::factory()->online()->create()->account;
        $ledger = app(FinancialLedger::class);
        $ledger->ingest($account, 'mt5', [$this->deal()]);

        $this->assertSame(1, $ledger->ingest($account, 'mt5', [$this->deal(['gross_profit' => '999'])])['conflicts']);
        $ledger->ingest($account, 'mt5', [$this->deal()]);

        $this->assertDatabaseHas('financial_deals', ['gross_profit' => '10.00000000', 'conflicted' => true]);
        $this->assertDatabaseCount('financial_deal_revisions', 0);
    }

    public function test_newer_broker_revision_retains_previous_proof_and_ignores_old_replays(): void
    {
        $this->freezeTime();
        $account = TerminalLink::factory()->online()->create()->account;
        $ledger = app(FinancialLedger::class);
        $old = $this->deal(['source_revision' => now()->subSeconds(3)->getTimestampMs()]);
        $ledger->ingest($account, 'mt5', [$old]);

        $changed = $this->deal(['source_revision' => now()->subSecond()->getTimestampMs(), 'gross_profit' => '20.12345678']);
        $this->assertSame(1, $ledger->ingest($account, 'mt5', [$changed])['revised']);
        $this->assertSame(1, $ledger->ingest($account, 'mt5', [$old])['replayed']);
        $this->assertDatabaseHas('financial_deals', ['gross_profit' => '20.12345678', 'conflicted' => false]);
        $this->assertDatabaseCount('financial_deal_revisions', 1);
        $previous = json_decode(DB::table('financial_deal_revisions')->value('previous_data'), true);
        $this->assertSame('10.00000000', $previous['gross_profit']);
    }

    public function test_older_revision_first_seen_after_a_newer_one_cannot_quarantine_or_replace_it(): void
    {
        $this->freezeTime();
        $account = TerminalLink::factory()->online()->create()->account;
        $ledger = app(FinancialLedger::class);
        $ledger->ingest($account, 'mt5', [$this->deal(['source_revision' => now()->subSecond()->getTimestampMs(), 'gross_profit' => '20'])]);
        $result = $ledger->ingest($account, 'mt5', [$this->deal(['source_revision' => now()->subSeconds(3)->getTimestampMs(), 'gross_profit' => '10'])]);
        $this->assertSame(1, $result['replayed']);
        $this->assertSame(0, $result['conflicts']);
        $this->assertDatabaseHas('financial_deals', ['gross_profit' => '20.00000000', 'conflicted' => false]);
        $this->assertDatabaseCount('financial_deal_revisions', 0);
    }

    #[DataProvider('invalidAmounts')]
    public function test_invalid_financial_data_rejects_the_entire_batch_before_writing(array $changes): void
    {
        $account = TerminalLink::factory()->online()->create()->account;
        try {
            app(FinancialLedger::class)->ingest($account, 'mt5', [$this->deal(['external_id' => 'valid']), $this->deal($changes)]);
            $this->fail('Invalid financial data was accepted.');
        } catch (InvalidArgumentException) {
            $this->assertDatabaseCount('financial_deals', 0);
        }
    }

    public static function invalidAmounts(): array
    {
        return [[['gross_profit' => 0.1]], [['fee' => '0.000000001']], [['commission' => '1e3']], [['currency' => 'USD']],
            [['kind' => 'cashflow']], [['cashflow' => '100']], [['occurred_at' => '2026-02-30T12:00:00Z']],
            [['basis' => 'closed_trade']], [['source_revision' => true]], [['costs_complete' => 'true']]];
    }

    public function test_rule_attribution_uses_persisted_follower_identity_and_excludes_shared_netting(): void
    {
        $copy = TerminalCopy::factory()->create(['follower_position_ref' => 'position-1']);
        $account = TradingAccount::findOrFail($copy->rule->follower_account_id);
        $ledger = app(FinancialLedger::class);
        $ledger->ingest($account, 'mt5', [$this->deal(['copy_rule_id' => 99999])]);
        $this->assertDatabaseHas('financial_deals', ['copy_rule_id' => $copy->copy_rule_id]);

        $account->update(['account_type' => 'NETTED']);
        $ledger->ingest($account->fresh(), 'mt5', [$this->deal(['external_id' => 'netted'])]);
        $this->assertDatabaseHas('financial_deals', ['external_id' => 'netted', 'copy_rule_id' => null]);
    }

    public function test_coverage_is_bound_to_account_and_window_and_retains_observed_equity(): void
    {
        $account = TerminalLink::factory()->online()->create()->account;
        $ledger = app(FinancialLedger::class);
        $from = now()->subDay()->toISOString();
        $to = now()->subMinute()->toISOString();
        $ledger->coverage($account, 'mt5', $from, $to, false, 'importing');
        $ledger->coverage($account, 'mt5', $from, $to, true, 'complete', ['balance' => '100', 'equity' => '98.12345678',
            'unrealized_pnl' => '-1.87654322', 'currency' => 'EUR', 'observed_at' => now()->toISOString()]);

        $this->assertDatabaseCount('financial_sync_windows', 1);
        $this->assertDatabaseHas('financial_sync_windows', ['trading_account_id' => $account->id, 'complete' => true]);
        $this->assertDatabaseHas('financial_equity_snapshots', ['equity' => '98.12345678']);
        $account->update(['mode' => 'paper']);
        $this->expectException(InvalidArgumentException::class);
        $ledger->ingest($account->fresh(), 'mt5', [$this->deal()]);
    }

    private function deal(array $changes = []): array
    {
        return [...['external_id' => 'deal-1', 'occurred_at' => now()->subMinute()->toISOString(), 'kind' => 'close', 'basis' => 'deal_cashflow',
            'position_ref' => 'position-1', 'order_ref' => null, 'symbol' => 'EURUSD', 'side' => 'sell', 'volume' => '0.1', 'volume_unit' => 'lots',
            'price' => '1.1200', 'currency' => 'EUR', 'gross_profit' => '10', 'commission' => '-1', 'swap' => '-0.5', 'fee' => '0',
            'cashflow' => '0', 'costs_complete' => true], ...$changes];
    }
}
