<?php

namespace Tests\Feature;

use App\Models\TerminalLink;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TerminalFinancialTest extends TestCase
{
    use RefreshDatabase;

    private function reporter(string $platform = 'mt5', string $zone = 'UTC'): array
    {
        $this->freezeTime();
        Cache::flush();
        Http::preventStrayRequests();
        $token = 'dt_'.str_repeat('a', 64);
        $link = TerminalLink::factory()->online()->create(['platform' => $platform, 'token_hash' => hash('sha256', $token)]);
        config(['financial.terminal_timezones' => [$link->id => $zone]]);

        return [$link, $token];
    }

    private function identity(TerminalLink $link): array
    {
        return ['observed_at' => now()->getTimestampMs(), 'account' => ['platform' => $link->platform, 'login' => $link->login,
            'server' => $link->server, 'demo' => true, 'currency' => $link->account->currency]];
    }

    private function plan(TerminalLink $link, string $token): array
    {
        $reply = $this->withToken($token)->postJson('/api/terminal/v1/financial/plan', $this->identity($link))->assertOk();
        $this->assertStringContainsString('no-store', $reply->headers->get('Cache-Control'));
        $fields = explode('|', trim($reply->getContent()));
        $this->assertSame('HISTORY', $fields[0]);

        return ['plan_id' => $fields[1], 'page_id' => $fields[2], 'from' => (int) $fields[3], 'to' => (int) $fields[4], 'index' => (int) $fields[5]];
    }

    private function deal(array $plan, string $platform = 'mt5', array $changes = []): array
    {
        return array_replace(['external_id' => '1001', 'broker_time_ms' => $plan['from'] + 3600000,
            'kind' => 'close', 'basis' => $platform === 'mt4' ? 'closed_trade' : 'deal_cashflow', 'position_ref' => '5001', 'order_ref' => '6001',
            'symbol' => 'EURUSD', 'side' => 'buy', 'volume' => '0.10000000', 'volume_unit' => 'lots', 'price' => '1.1234567890',
            'currency' => 'EUR', 'gross_profit' => '12.12345000', 'commission' => '-0.23000000', 'swap' => '-0.10000000', 'fee' => '0', 'cashflow' => '0',
            'costs_complete' => true, 'source_revision' => null], $changes);
    }

    private function page(TerminalLink $link, array $plan, array $changes = []): array
    {
        return array_replace($this->identity($link), ['plan_id' => $plan['plan_id'], 'page_id' => $plan['page_id'], 'index' => $plan['index'],
            'next_index' => $plan['index'] + 1, 'total' => $plan['index'] + 1, 'complete' => $link->platform === 'mt5',
            'history_digest' => $link->platform === 'mt5' ? hash('sha256', 'fixture-history') : null,
            'reason' => $link->platform === 'mt4' ? 'loaded_history_only' : 'ok', 'deals' => [$this->deal($plan, $link->platform)]], $changes);
    }

    public function test_mt5_imports_real_exact_ledger_rows_and_replays_without_trading_side_effects(): void
    {
        [$link, $token] = $this->reporter();
        $plan = $this->plan($link, $token);
        $page = $this->page($link, $plan);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $page)->assertOk()->assertContent('ACK|'.$plan['page_id']."\n");
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $page)->assertOk();
        $this->assertDatabaseCount('financial_deals', 1);
        $row = DB::table('financial_deals')->sole();
        $this->assertSame('12.12345000', $row->gross_profit);
        $this->assertSame('-0.23000000', $row->commission);
        $this->assertSame($plan['from'] + 3600000, (int) $row->occurred_at_ms);
        $this->assertNull($row->copy_rule_id);
        $this->assertDatabaseHas('financial_sync_windows', ['trading_account_id' => $link->trading_account_id, 'complete' => true]);
        foreach (['trade_events', 'copy_executions', 'terminal_commands', 'terminal_netting_commands', 'billing_usages', 'jobs'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Http::assertNothingSent();
    }

    public function test_mt4_order_components_are_exact_while_loaded_history_remains_uncertified(): void
    {
        [$link, $token] = $this->reporter('mt4');
        $plan = $this->plan($link, $token);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $this->page($link, $plan))->assertOk();
        $this->assertDatabaseHas('financial_deals', ['source' => 'mt4', 'basis' => 'closed_trade', 'costs_complete' => true, 'fee' => '0.00000000']);
        $this->assertDatabaseHas('financial_sync_windows', ['trading_account_id' => $link->trading_account_id, 'complete' => false, 'reason' => 'loaded_history_only']);
    }

    public function test_live_history_requires_server_opt_in_and_matching_account_environment(): void
    {
        [$link, $token] = $this->reporter();
        $data = $this->identity($link);
        $data['account']['demo'] = false;
        $data['account']['live_opt_in'] = true;
        $link->account->update(['mode' => 'terminal_live']);
        config(['trading.live_enabled' => false]);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/plan', $data)->assertUnprocessable();
        config(['trading.live_enabled' => true]);
        $missingConsent = $data;
        unset($missingConsent['account']['live_opt_in']);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/plan', $missingConsent)->assertUnprocessable();
        $this->withToken($token)->postJson('/api/terminal/v1/financial/plan', $data)->assertOk()->assertSeeText('HISTORY|');
        $data['account']['demo'] = true;
        $this->withToken($token)->postJson('/api/terminal/v1/financial/plan', $data)->assertForbidden();
        $this->assertDatabaseCount('financial_deals', 0);
    }

    public function test_server_owns_pagination_and_certifies_only_after_the_last_page(): void
    {
        [$link, $token] = $this->reporter();
        $plan = $this->plan($link, $token);
        $first = $this->page($link, $plan, ['next_index' => 200, 'total' => 201]);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $first)->assertOk();
        $this->assertDatabaseHas('financial_sync_windows', ['complete' => false]);
        $next = $this->plan($link, $token);
        $this->assertSame(200, $next['index']);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $this->page($link, $next,
            ['deals' => [$this->deal($next, changes: ['external_id' => '1002'])], 'total' => 201, 'next_index' => 201]))->assertOk();
        $this->assertDatabaseCount('financial_deals', 2);
        $this->assertDatabaseHas('financial_sync_windows', ['complete' => true]);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $first)->assertStatus(409);
    }

    public function test_history_requires_native_auth_exact_identity_and_no_browser_origin(): void
    {
        [$link, $token] = $this->reporter();
        $identity = $this->identity($link);
        $this->postJson('/api/terminal/v1/financial/plan', $identity)->assertUnauthorized();
        $this->actingAs(User::findOrFail($link->user_id))
            ->postJson('/api/terminal/v1/financial/plan', $identity)->assertUnauthorized();
        $this->withToken($token)->withHeader('Origin', 'https://copier.example')->postJson('/api/terminal/v1/financial/plan', $identity)->assertForbidden();
        $this->flushHeaders();
        $identity['account']['login'] = '999999999';
        $this->withToken($token)->postJson('/api/terminal/v1/financial/plan', $identity)->assertForbidden();
        $link->update(['status' => 'revoked']);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/plan', $this->identity($link))->assertUnauthorized();
        $this->assertDatabaseCount('financial_deals', 0);
    }

    public function test_a_different_terminal_cannot_use_another_accounts_plan(): void
    {
        [$link, $token] = $this->reporter();
        $plan = $this->plan($link, $token);
        $otherToken = 'dt_'.str_repeat('b', 64);
        $other = TerminalLink::factory()->online()->create(['token_hash' => hash('sha256', $otherToken)]);
        config(['financial.terminal_timezones' => [$link->id => 'UTC', $other->id => 'UTC']]);
        $this->withToken($otherToken)->postJson('/api/terminal/v1/financial/page', $this->page($other, $plan))->assertStatus(409);
        $this->assertDatabaseCount('financial_deals', 0);
    }

    public function test_server_timezone_is_required_and_no_offset_is_guessed(): void
    {
        [$link, $token] = $this->reporter();
        config(['financial.terminal_timezones' => []]);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/plan', $this->identity($link))->assertOk()->assertContent("WAIT|timezone_unavailable\n");
        $this->assertDatabaseHas('financial_sync_windows', ['complete' => false, 'reason' => 'timezone_unavailable']);
        $this->assertDatabaseCount('financial_deals', 0);
    }

    #[DataProvider('invalidFields')]
    public function test_ingress_rejects_non_native_types_unbounded_or_forged_accounting_fields(string $field, mixed $value): void
    {
        [$link, $token] = $this->reporter();
        $plan = $this->plan($link, $token);
        $page = $this->page($link, $plan);
        data_set($page, $field, $value);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $page)->assertUnprocessable();
        $this->assertDatabaseCount('financial_deals', 0);
    }

    public static function invalidFields(): array
    {
        return [
            'bool integer' => ['index', false], 'float integer' => ['index', 0.5], 'numeric string integer' => ['index', '0'],
            'integer boolean' => ['complete', 1], 'float money' => ['deals.0.gross_profit', 12.5],
            'scientific money' => ['deals.0.gross_profit', '1e3'], 'money precision' => ['deals.0.commission', '-0.123456789'],
            'nullable unknown fee' => ['deals.0.fee', null], 'integer cost completeness' => ['deals.0.costs_complete', 1],
            'unsupported revision' => ['deals.0.source_revision', 1700000000000],
            'foreign currency' => ['deals.0.currency', 'USD'], 'missing volume unit' => ['deals.0.volume_unit', null],
            'cashflow mixed with PnL' => ['deals.0.cashflow', '100'], 'forged attribution' => ['deals.0.copy_rule_id', 1],
            'forged owner' => ['user_id', 1],
            'unsupported calendar year' => ['deals.0.broker_time_ms', 253402300800000],
            'maximum JSON timestamp' => ['deals.0.broker_time_ms', 9007199254740991],
            'date outside assigned window' => ['deals.0.broker_time_ms', 4102444799999],
        ];
    }

    public function test_replay_content_and_page_boundaries_cannot_change_after_acknowledgement(): void
    {
        [$link, $token] = $this->reporter();
        $plan = $this->plan($link, $token);
        $page = $this->page($link, $plan);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $this->page($link, $plan, ['next_index' => 201, 'total' => 201]))->assertUnprocessable();
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $page)->assertOk();
        $page['deals'][0]['gross_profit'] = '99';
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $page)->assertStatus(409);
        $this->assertDatabaseCount('financial_deals', 1);
    }

    public function test_changed_history_totals_reset_the_cursor_without_certifying_or_ingesting_that_page(): void
    {
        [$link, $token] = $this->reporter();
        $plan = $this->plan($link, $token);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $this->page($link, $plan, ['total' => 2]))->assertOk();
        $next = $this->plan($link, $token);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $this->page($link, $next,
            ['total' => 3, 'deals' => [$this->deal($next, changes: ['external_id' => '1002'])]]))->assertOk();
        $this->assertSame(0, $this->plan($link, $token)['index']);
        $this->assertDatabaseCount('financial_deals', 1);
        $this->assertDatabaseHas('financial_sync_windows', ['complete' => false, 'reason' => 'history_changed']);
    }

    public function test_dense_mt5_windows_are_split_without_advancing_or_importing_unknown_rows(): void
    {
        [$link, $token] = $this->reporter();
        $plan = $this->plan($link, $token);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $this->page($link, $plan,
            ['total' => 10001, 'next_index' => 0, 'complete' => false, 'reason' => 'window_too_large', 'deals' => []]))->assertOk();
        $shorter = $this->plan($link, $token);
        $this->assertSame($plan['from'], $shorter['from']);
        $this->assertLessThan($plan['to'], $shorter['to']);
        $this->assertSame(0, $shorter['index']);
        $this->assertDatabaseCount('financial_deals', 0);
    }

    public function test_reduced_totals_and_same_count_history_changes_restart_at_zero(): void
    {
        [$link, $token] = $this->reporter();
        $plan = $this->plan($link, $token);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $this->page($link, $plan, ['total' => 3, 'next_index' => 2]))->assertOk();
        $next = $this->plan($link, $token);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $this->page($link, $next,
            ['total' => 1, 'next_index' => 0, 'complete' => false, 'reason' => 'history_changed', 'deals' => []]))->assertOk();
        $reset = $this->plan($link, $token);
        $this->assertSame(0, $reset['index']);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $this->page($link, $reset, ['total' => 2]))->assertOk();
        $next = $this->plan($link, $token);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $this->page($link, $next,
            ['total' => 2, 'deals' => [], 'history_digest' => hash('sha256', 'changed-content-same-total')]))->assertOk();
        $this->assertSame(0, $this->plan($link, $token)['index']);
        $this->assertDatabaseHas('financial_sync_windows', ['complete' => false, 'reason' => 'history_changed']);
        $this->assertDatabaseCount('financial_deals', 1);
    }

    public function test_density_change_after_the_first_page_restarts_the_smaller_window_at_zero(): void
    {
        [$link, $token] = $this->reporter();
        $plan = $this->plan($link, $token);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $this->page($link, $plan, ['total' => 2]))->assertOk();
        $next = $this->plan($link, $token);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $this->page($link, $next,
            ['total' => 10001, 'next_index' => 1, 'complete' => false, 'reason' => 'window_too_large', 'deals' => []]))->assertOk();
        $shorter = $this->plan($link, $token);
        $this->assertSame(0, $shorter['index']);
        $this->assertLessThan($plan['to'], $shorter['to']);
        $this->assertDatabaseHas('financial_sync_windows', ['complete' => false, 'reason' => 'window_too_large']);
    }

    public function test_mt5_cashflows_stay_separate_and_positive_commission_rebates_keep_their_sign(): void
    {
        [$link, $token] = $this->reporter();
        $plan = $this->plan($link, $token);
        $cash = $this->deal($plan, changes: ['external_id' => 'cash-1', 'kind' => 'cashflow', 'position_ref' => null, 'order_ref' => null,
            'symbol' => null, 'side' => null, 'volume' => null, 'volume_unit' => null, 'price' => null,
            'gross_profit' => '0', 'commission' => '0', 'swap' => '0', 'fee' => '0', 'cashflow' => '-100']);
        $rebate = $this->deal($plan, changes: ['external_id' => 'rebate-1', 'commission' => '0.23']);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $this->page($link, $plan,
            ['total' => 2, 'next_index' => 2, 'deals' => [$cash, $rebate]]))->assertOk();
        $this->assertDatabaseHas('financial_deals', ['external_id' => 'cash-1', 'gross_profit' => '0.00000000', 'cashflow' => '-100.00000000']);
        $this->assertDatabaseHas('financial_deals', ['external_id' => 'rebate-1', 'commission' => '0.23000000']);
    }

    public function test_server_converts_an_unambiguous_broker_time_using_the_configured_historical_zone(): void
    {
        [$link, $token] = $this->reporter(zone: 'Europe/Athens');
        $plan = $this->plan($link, $token);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $this->page($link, $plan))->assertOk();
        $expected = CarbonImmutable::now('UTC')->subDays(366)->startOfDay()->addHour()->getTimestampMs();
        $this->assertSame($expected, (int) DB::table('financial_deals')->sole()->occurred_at_ms);
    }

    public function test_batch_size_and_verified_demo_state_are_enforced_before_ingestion(): void
    {
        [$link, $token] = $this->reporter();
        $plan = $this->plan($link, $token);
        $deals = array_map(fn (int $index): array => $this->deal($plan, changes: ['external_id' => (string) (1000 + $index)]), range(1, 201));
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $this->page($link, $plan,
            ['total' => 201, 'next_index' => 200, 'deals' => $deals]))->assertUnprocessable()->assertJsonValidationErrors('deals');
        $link->account->update(['mode' => 'terminal_pending']);
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $this->page($link, $plan))->assertForbidden();
        $this->assertDatabaseCount('financial_deals', 0);
    }

    #[DataProvider('dstTimes')]
    public function test_ambiguous_or_nonexistent_broker_times_are_rejected_without_fabricated_utc(string $now, string $broker): void
    {
        [$link, $token] = $this->reporter(zone: 'Europe/Athens');
        $this->travelTo(CarbonImmutable::parse($now));
        config(['financial.history_days' => 1]);
        $plan = $this->plan($link, $token);
        $time = CarbonImmutable::parse($broker, 'UTC')->getTimestampMs();
        $this->withToken($token)->postJson('/api/terminal/v1/financial/page', $this->page($link, $plan,
            ['deals' => [$this->deal($plan, changes: ['broker_time_ms' => $time])]]))->assertUnprocessable()->assertContent("REJECT|timezone_ambiguous\n");
        $this->assertDatabaseCount('financial_deals', 0);
        $this->assertDatabaseHas('financial_sync_windows', ['complete' => false, 'reason' => 'timezone_ambiguous']);
    }

    public static function dstTimes(): array
    {
        return [['2026-10-25T15:00:00Z', '2026-10-25 03:30:00'], ['2026-03-29T15:00:00Z', '2026-03-29 03:30:00']];
    }

    public function test_history_ea_and_common_include_are_authenticated_downloads(): void
    {
        foreach (['history-mt4', 'history-mt5', 'financial-common'] as $name) {
            $this->getJson('/api/v1/terminals/download/'.$name)->assertUnauthorized();
        }
        $this->actingAs(User::factory()->create());
        foreach (['history-mt4' => 'DuplikatHistoryMT4.mq4', 'history-mt5' => 'DuplikatHistoryMT5.mq5', 'financial-common' => 'DuplikatFinancial.mqh'] as $name => $filename) {
            $this->get('/api/v1/terminals/download/'.$name)->assertOk()->assertDownload($filename);
        }
    }
}
