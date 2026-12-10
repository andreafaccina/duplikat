<?php

namespace Tests\Feature;

use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\FinancialHistoryReader;
use Illuminate\Support\Sleep;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CTraderFinancialHistoryReaderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
    }

    public function test_saturated_windows_are_split_without_skipping_equal_timestamp_fills(): void
    {
        $calls = [];
        $fences = 0;
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->andReturnUsing(function (int $type, array $payload, int $expected) use (&$calls): array {
            $calls[] = [$type, $payload['fromTimestamp'], $payload['toTimestamp']];
            $this->assertSame($type === 2133 ? 2134 : 2144, $expected);
            if ($type === 2143) {
                return ['ctidTraderAccountId' => 100, 'depositWithdraw' => []];
            }

            return ['ctidTraderAccountId' => 100, 'deal' => [$this->deal(1, $payload['fromTimestamp']), $this->deal(2, $payload['fromTimestamp'])],
                'hasMore' => $payload['toTimestamp'] - $payload['fromTimestamp'] === 3];
        });
        $result = app(FinancialHistoryReader::class)->read($client, '100', 1000, 1003, 'USD', ['1' => 'EURUSD'], function () use (&$fences): void {
            $fences++;
        });

        $this->assertTrue($result['complete']);
        $this->assertSame([[2133, 1000, 1003], [2133, 1000, 1001], [2133, 1002, 1003], [2143, 1000, 1003]], $calls);
        $this->assertSame(4, $fences);
        $this->assertCount(6, $result['deals']);
        Sleep::assertSleptTimes(3);
    }

    public function test_a_saturated_single_millisecond_and_request_limit_never_certify_coverage(): void
    {
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->andReturn(['ctidTraderAccountId' => 100, 'deal' => [$this->deal(1, 1000)], 'hasMore' => true]);
        $result = app(FinancialHistoryReader::class)->read($client, '100', 1000, 1000, 'USD', [], fn () => null, 1);
        $this->assertFalse($result['complete']);
        $this->assertContains('financial_history_millisecond_saturated', $result['issues']);
        $this->assertContains('financial_history_request_or_row_limit', $result['issues']);
        $this->assertSame(1, $result['requests']);
    }

    public function test_cashflows_use_bounded_inclusive_week_windows_and_unknown_operations_mark_incomplete(): void
    {
        $windows = [];
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->andReturnUsing(function (int $type, array $payload) use (&$windows): array {
            if ($type === 2133) {
                return ['ctidTraderAccountId' => 100, 'deal' => [], 'hasMore' => false];
            }
            $windows[] = [$payload['fromTimestamp'], $payload['toTimestamp']];

            return ['ctidTraderAccountId' => 100, 'depositWithdraw' => [['operationType' => 19, 'balanceHistoryId' => 1, 'changeBalanceTimestamp' => $payload['fromTimestamp'], 'delta' => 100, 'moneyDigits' => 2]]];
        });
        $result = app(FinancialHistoryReader::class)->read($client, '100', 0, 604800001, 'USD', [], fn () => null);
        $this->assertSame([[0, 604800000], [604800001, 604800001]], $windows);
        $this->assertSame('unsupported_balance_operation', $result['reason']);
        $this->assertFalse($result['complete']);
    }

    public function test_out_of_window_rows_and_missing_money_do_not_create_complete_history(): void
    {
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->with(2133, Mockery::any(), 2134)->andReturn(['ctidTraderAccountId' => 100, 'hasMore' => false,
            'deal' => [$this->deal(1, 999), [...$this->deal(2, 1000), 'commission' => null]]]);
        $client->shouldReceive('request')->with(2143, Mockery::any(), 2144)->andReturn(['ctidTraderAccountId' => 100, 'depositWithdraw' => []]);
        $result = app(FinancialHistoryReader::class)->read($client, '100', 1000, 1001, 'USD', [], fn () => null);
        $this->assertFalse($result['complete']);
        $this->assertSame(['financial_history_deal_outside_window', 'missing_cost_components'], $result['issues']);
        $this->assertCount(1, $result['deals']);
    }

    public function test_another_accounts_response_is_rejected_before_any_mapping(): void
    {
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldReceive('request')->once()->andReturn(['ctidTraderAccountId' => 101, 'deal' => [], 'hasMore' => false]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('financial_history_account_mismatch');
        app(FinancialHistoryReader::class)->read($client, '100', 0, 1, 'USD', [], fn () => null);
    }

    public function test_lease_fence_is_checked_before_network_request(): void
    {
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldNotReceive('request');
        $this->expectExceptionMessage('lease_lost');
        app(FinancialHistoryReader::class)->read($client, '100', 0, 1, 'USD', [], function (): void {
            throw new RuntimeException('lease_lost');
        });
    }

    public function test_invalid_bounds_are_rejected_without_network_access(): void
    {
        $client = Mockery::mock(DemoClientContract::class);
        $client->shouldNotReceive('request');
        foreach ([[-1, 1, 20], [2, 1, 20], [0, 31 * 86400000 + 1, 20], [0, 1, 0], [0, 1, 21]] as [$from,$to,$budget]) {
            try {
                app(FinancialHistoryReader::class)->read($client, '100', $from, $to, 'USD', [], fn () => null, $budget);
                $this->fail('Invalid bounds must not reach the broker.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertSame('financial_history_bounds_invalid', $exception->getMessage());
            }
        }
    }

    private function deal(int $id, int $time): array
    {
        return ['dealId' => $id, 'orderId' => 20, 'positionId' => 30, 'symbolId' => 1, 'volume' => 100, 'filledVolume' => 100,
            'createTimestamp' => $time, 'executionTimestamp' => $time, 'tradeSide' => 1, 'dealStatus' => 2, 'commission' => -10, 'moneyDigits' => 2];
    }
}
