<?php

namespace Tests\Feature;

use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Models\TradingAccount;
use App\Trading\PositionSlices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PositionSlicesTest extends TestCase
{
    use RefreshDatabase;

    public function test_rollback_preserves_slice_identity_history(): void
    {
        $this->freezeTime();
        $accountId = TerminalLink::factory()->online()->create()->trading_account_id;
        app(PositionSlices::class)->expand($accountId, [$this->position()], false);
        $migration = require database_path('migrations/2026_12_08_193831_create_master_position_states_table.php');
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    private function position(int $volume = 100000, string $side = 'buy'): array
    {
        return ['position_ref' => 'net-position', 'symbol' => 'EURUSD', 'side' => $side, 'volume_micros' => $volume,
            'opened_at' => now()->subSecond()->getTimestampMs(), 'stop_loss' => '0'];
    }

    public function test_increases_are_stable_separate_slices_and_reductions_remove_newest_first(): void
    {
        $this->freezeTime();
        $link = TerminalLink::factory()->online()->create();
        $accountId = $link->trading_account_id;
        TerminalSnapshot::factory()->create(['terminal_link_id' => $link->id]);
        $slices = app(PositionSlices::class);
        $first = $slices->expand($accountId, [$this->position()], false);
        $this->assertSame('net-position', $first[0]['position_ref']);
        $this->travel(2)->seconds();
        $increased = $slices->expand($accountId, [$this->position(150000)], false);
        $this->assertCount(2, $increased);
        $this->assertSame([100000, 50000], array_column($increased, 'volume_micros'));
        $this->assertSame(now()->getTimestampMs(), $increased[1]['opened_at']);
        $this->assertSame($increased, $slices->expand($accountId, [$this->position(150000)], false));
        $reduced = $slices->expand($accountId, [$this->position(120000)], false);
        $this->assertSame([100000, 20000], array_column($reduced, 'volume_micros'));
        $this->assertSame($increased[1]['position_ref'], $reduced[1]['position_ref']);
    }

    public function test_reversal_and_reuse_get_new_identities_without_reopening_the_old_copy(): void
    {
        $this->freezeTime();
        $accountId = TerminalLink::factory()->online()->create()->trading_account_id;
        TradingAccount::whereKey($accountId)->update(['account_type' => 'NETTED']);
        $slices = app(PositionSlices::class);
        $first = $slices->expand($accountId, [$this->position()], false);
        $reversed = $slices->expand($accountId, [$this->position(50000, 'sell')], false);
        $this->assertCount(1, $reversed);
        $this->assertNotSame($first[0]['position_ref'], $reversed[0]['position_ref']);
        $this->assertSame('sell', $reversed[0]['side']);
        $this->assertSame([], $slices->expand($accountId, [], false));
        $reused = $slices->expand($accountId, [$this->position(50000, 'sell')], false);
        $this->assertNotSame($reversed[0]['position_ref'], $reused[0]['position_ref']);
        $this->assertDatabaseCount('master_position_states', 1);
    }

    public function test_ctrader_native_units_are_never_converted_or_rounded_when_sliced(): void
    {
        $this->freezeTime();
        $accountId = TerminalLink::factory()->online()->create()->trading_account_id;
        $slices = app(PositionSlices::class);
        $position = ['positionId' => 7001, 'tradeData' => ['symbolId' => 42, 'tradeSide' => 1, 'volume' => 9007199254740991, 'openTimestamp' => now()->getTimestampMs()]];
        $first = $slices->expand($accountId, [$position], true);
        $this->assertSame(9007199254740991, $first[0]['tradeData']['volume']);
        $position['tradeData']['volume'] += 3;
        $increased = $slices->expand($accountId, [$position], true);
        $this->assertSame(3, $increased[1]['tradeData']['volume']);
    }

    public function test_reconnection_cannot_make_an_old_volume_increase_look_fresh(): void
    {
        $this->freezeTime();
        $link = TerminalLink::factory()->online()->create();
        TerminalSnapshot::factory()->create(['terminal_link_id' => $link->id, 'observed_at' => now()->subMinutes(10)]);
        $position = $this->position();
        $position['opened_at'] = now()->subHour()->getTimestampMs();
        app(PositionSlices::class)->expand($link->trading_account_id, [$position], false);
        $position['volume_micros'] = 200000;
        $increased = app(PositionSlices::class)->expand($link->trading_account_id, [$position], false);
        $this->assertSame($position['opened_at'], $increased[1]['opened_at']);
        $this->assertNotSame(now()->getTimestampMs(), $increased[1]['opened_at']);
    }
}
