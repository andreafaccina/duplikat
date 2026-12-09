<?php

namespace Tests\Feature;

use App\Models\TerminalLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TerminalEconomicSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_broker_economics_are_bound_to_authenticated_account_and_disappear_when_not_supplied_by_next_snapshot(): void
    {
        $this->freezeTime();
        [$link, $token] = $this->pair();
        $payload = $this->payload($link);
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $payload)->assertOk();

        $snapshot = $link->account->fresh()->economic_snapshot;
        $this->assertSame((string) $link->trading_account_id, $snapshot['account_id']);
        $this->assertSame('terminal_broker', $snapshot['source']);
        $this->assertSame('5000.12345678', $snapshot['equity']);
        $this->assertSame('EUR', $snapshot['currency']);
        $this->assertSame(0, $link->account->fresh()->config_version);
        $this->assertSame('0.00001', $link->fresh()->snapshot->symbols[0]['economics']['tick_size']);
        unset($payload['account']['economics']);
        $payload['sequence'] = 2;
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $payload)->assertOk();
        $this->assertNull($link->account->fresh()->economic_snapshot);
    }

    #[DataProvider('invalidEconomics')]
    public function test_invalid_monetary_data_or_forged_provenance_never_enters_a_snapshot(string $path, mixed $value): void
    {
        [$link, $token] = $this->pair();
        $payload = $this->payload($link);
        data_set($payload, $path, $value);

        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $payload, [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable();
        $this->assertNull($link->account->fresh()->economic_snapshot);
        $this->assertNull($link->fresh()->snapshot);
    }

    public static function invalidEconomics(): array
    {
        return ['float equity' => ['account.economics.equity', 5000.0], 'negative margin' => ['account.economics.margin_used', '-1'],
            'extra precision' => ['account.economics.free_margin', '1.000000001'], 'forged provenance' => ['account.economics.source', 'broker'],
            'float tick' => ['symbols.0.economics.tick_value_loss', 1.0], 'foreign shape' => ['symbols.0.economics.account_id', '999']];
    }

    private function pair(): array
    {
        $this->actingAs(User::factory()->create());
        $response = $this->postJson('/api/v1/terminals', ['name' => 'Demo', 'platform' => 'mt5', 'login' => '12345', 'server' => 'Broker-Demo',
            'max_order_micros' => 1000000, 'max_exposure_micros' => 5000000])->assertCreated();

        return [TerminalLink::findOrFail($response->json('link.id')), $response->json('agent_token')];
    }

    private function payload(TerminalLink $link): array
    {
        return ['session_id' => 'native-risk-session-1', 'sequence' => 1, 'observed_at' => now()->getTimestampMs(),
            'account' => ['platform' => $link->platform, 'login' => $link->login, 'server' => $link->server, 'demo' => true, 'hedged' => true,
                'connected' => true, 'trade_allowed' => true, 'currency' => 'EUR', 'economics' => ['balance' => '5100',
                    'equity' => '5000.12345678', 'margin_used' => '100', 'free_margin' => '4900.12345678', 'unrealized_pnl' => '-99.87654322']],
            'symbols' => [['name' => 'EURUSD', 'min_lot_micros' => 10000, 'max_lot_micros' => 100000000, 'lot_step_micros' => 10000,
                'contract_size' => '100000', 'digits' => 5, 'economics' => ['tick_size' => '0.00001', 'tick_value_loss' => '1',
                    'currency' => 'EUR', 'bid' => '1.10000', 'ask' => '1.10002', 'linear' => true]]],
            'positions' => [], 'receipts' => [], 'continuity_ok' => true];
    }
}
