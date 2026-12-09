<?php

namespace Tests\Feature;

use App\Models\TradingAccount;
use App\Models\User;
use App\Trading\CTrader\DemoClientContract;
use App\Trading\CTrader\EconomicSnapshotRefresh;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CTraderEconomicSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_broker_balance_net_pnl_and_margin_use_their_own_money_digits(): void
    {
        $this->freezeTime();
        $account = $this->account();
        $client = new EconomicBrokerFake;

        $this->assertNull(app(EconomicSnapshotRefresh::class)->refresh($account, $client, $this->positions()));

        $snapshot = $account->fresh()->economic_snapshot;
        $this->assertSame('9999.87654322', $snapshot['equity']);
        $this->assertSame('123.45', $snapshot['margin_used']);
        $this->assertSame('9876.42654322', $snapshot['free_margin']);
        $this->assertSame('-0.12345678', $snapshot['unrealized_pnl']);
        $this->assertSame((string) $account->id, $snapshot['account_id']);
        $this->assertSame([2121, 2187, 2112], $client->requests);
        $this->assertSame(0, $account->fresh()->config_version);
    }

    public function test_unsupported_margin_aggregation_still_allows_equity_but_exposes_no_invented_free_margin(): void
    {
        $account = $this->account();
        $client = new EconomicBrokerFake;
        $client->responses[2121]['trader']['totalMarginCalculationType'] = 'MAX';

        $this->assertNull(app(EconomicSnapshotRefresh::class)->refresh($account, $client, $this->positions()));
        $this->assertNull($account->economic_snapshot['margin_used']);
        $this->assertNull($account->economic_snapshot['free_margin']);
        $this->assertSame('9999.87654322', $account->economic_snapshot['equity']);
    }

    #[DataProvider('invalidResponses')]
    public function test_unverified_inconsistent_or_precision_losing_broker_data_invalidates_previous_economics(int $type, string $path, mixed $value): void
    {
        $account = $this->account();
        $account->forceFill(['economic_snapshot' => ['equity' => '999999']])->save();
        $client = new EconomicBrokerFake;
        data_set($client->responses[$type], $path, $value);

        $this->assertSame('risk_snapshot_unavailable', app(EconomicSnapshotRefresh::class)->refresh($account, $client, $this->positions()));
        $this->assertNull($account->fresh()->economic_snapshot);
    }

    public static function invalidResponses(): array
    {
        return ['foreign response' => [2121, 'ctidTraderAccountId', 999], 'foreign trader' => [2121, 'trader.ctidTraderAccountId', 999],
            'bonus' => [2121, 'trader.managerBonus', 100], 'float balance' => [2121, 'trader.balance', 1000000.0],
            'missing digits' => [2121, 'trader.moneyDigits', null], 'too precise' => [2187, 'moneyDigits', 9],
            'foreign pnl position' => [2187, 'positionUnrealizedPnL.0.positionId', 999],
            'missing pnl position' => [2187, 'positionUnrealizedPnL', []], 'changed currency' => [2112, 'asset.0.name', 'USD']];
    }

    public function test_no_positions_has_verified_zero_margin_and_empty_pnl_and_transport_failure_clears_the_snapshot(): void
    {
        $account = $this->account();
        $client = new EconomicBrokerFake;
        $client->responses[2187]['positionUnrealizedPnL'] = [];
        $this->assertNull(app(EconomicSnapshotRefresh::class)->refresh($account, $client, []));
        $this->assertSame('0', $account->economic_snapshot['margin_used']);
        unset($client->responses[2121]);

        $this->assertSame('risk_snapshot_unavailable', app(EconomicSnapshotRefresh::class)->refresh($account, $client, []));
        $this->assertNull($account->fresh()->economic_snapshot);
    }

    private function account(): TradingAccount
    {
        return TradingAccount::create(['user_id' => User::factory()->create()->id, 'name' => 'Demo', 'platform' => 'ctrader',
            'broker' => 'Demo', 'login' => '101', 'broker_account_id' => '101', 'mode' => 'ctrader_demo', 'currency' => 'EUR'])->refresh();
    }

    private function positions(): array
    {
        return [['positionId' => 7, 'usedMargin' => 12345, 'moneyDigits' => 2]];
    }
}

class EconomicBrokerFake implements DemoClientContract
{
    public array $requests = [];

    public array $responses = [2121 => ['ctidTraderAccountId' => 101, 'trader' => ['ctidTraderAccountId' => 101,
        'balance' => 1000000, 'moneyDigits' => 2, 'depositAssetId' => 1, 'totalMarginCalculationType' => 'SUM']],
        2187 => ['ctidTraderAccountId' => 101, 'moneyDigits' => 8, 'positionUnrealizedPnL' => [['positionId' => 7, 'netUnrealizedPnL' => -12345678]]],
        2112 => ['ctidTraderAccountId' => 101, 'asset' => [['assetId' => 1, 'name' => 'EUR']]]];

    public function connect(): void {}

    public function close(): void {}

    public function drain(): void {}

    public function waitForEvents(float $timeoutSeconds): array
    {
        return [];
    }

    public function request(int $type, array $payload, int $expectedType, ?string $messageId = null): array
    {
        $this->requests[] = $type;

        return $this->responses[$type] ?? throw new RuntimeException('Unexpected request');
    }
}
