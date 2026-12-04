<?php

namespace Tests\Feature;

use App\Models\BillingUsage;
use App\Models\CopyRule;
use App\Models\TerminalCommand;
use App\Models\TerminalCopy;
use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Models\User;
use App\Trading\Terminal\TerminalCoordinator;
use App\Trading\Terminal\TerminalDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TerminalSymbolMappingTest extends TestCase
{
    use RefreshDatabase;

    private function spec(string $name, array $changes = []): array
    {
        return [...['name' => $name, 'min_lot_micros' => 10000, 'max_lot_micros' => 100000000,
            'lot_step_micros' => 10000, 'contract_size' => '100000', 'digits' => 5, 'base_currency' => 'EUR', 'quote_currency' => 'USD'], ...$changes];
    }

    private function source(string $symbol, array $changes = []): array
    {
        return [...['position_ref' => 'master-position-1', 'ticket' => '7001', 'symbol' => $symbol, 'side' => 'buy', 'volume_micros' => 100000,
            'opened_at' => now()->subSecond()->getTimestampMs(), 'stop_loss' => '1.05000', 'take_profit' => '1.15000', 'magic' => 0, 'comment' => ''], ...$changes];
    }

    /** @return array{User, TerminalLink, TerminalLink, CopyRule} */
    private function scenario(string $source = 'EURUSD', string $target = 'EURUSD.a', array $targetChanges = []): array
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $master = TerminalLink::factory()->online()->create(['user_id' => $owner->id, 'platform' => 'mt4']);
        $follower = TerminalLink::factory()->online()->create(['user_id' => $owner->id, 'platform' => 'mt5']);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $master->id, 'symbols' => [$this->spec($source)], 'positions' => [$this->source($source)]]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $follower->id, 'symbols' => [$this->spec($target, $targetChanges)]]);
        $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->trading_account_id, 'follower_account_id' => $follower->trading_account_id,
            'symbols' => ['EURUSD'], 'symbol_mappings' => ['EURUSD' => ['master' => $source, 'follower' => $target]], 'multiplier_bps' => 5000, 'created_at' => now()->subSeconds(5)]);

        return [$owner, $master, $follower, $rule];
    }

    private function reconcile(User $owner): void
    {
        DB::transaction(function () use ($owner): void {
            User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
            app(TerminalCoordinator::class)->reconcile($owner->id);
        });
    }

    private function claim(TerminalLink $follower): ?string
    {
        return DB::transaction(function () use ($follower): ?string {
            User::whereKey($follower->user_id)->lockForUpdate()->firstOrFail();
            $current = TerminalLink::whereKey($follower->id)->lockForUpdate()->firstOrFail();

            return app(TerminalDelivery::class)->claim($current);
        });
    }

    private function acceptOpen(User $owner, TerminalLink $follower): array
    {
        $open = TerminalCommand::where('kind', 'open')->sole();
        $position = $this->source($open->payload['symbol'], ['position_ref' => 'follower-position-1', 'ticket' => '9001', 'volume_micros' => $open->requested_volume_micros,
            'magic' => $open->magic, 'comment' => 'DK:'.substr($open->command_id, 0, 24)]);
        $follower->snapshot->update(['positions' => [$position]]);
        $this->reconcile($owner);

        return $position;
    }

    public static function mappedSources(): array
    {
        return ['standard master' => ['EURUSD'], 'suffixed master' => ['EURUSD.m']];
    }

    #[DataProvider('mappedSources')]
    public function test_a_mapped_open_freezes_both_names_and_replays_consume_only_one_trade(string $source): void
    {
        [$owner, , $follower, $rule] = $this->scenario($source);

        $this->reconcile($owner);
        $this->reconcile($owner);
        $line = $this->claim($follower);

        $this->assertStringContainsString('|open|EURUSD.a|buy|50000|', $line);
        $this->assertDatabaseHas('terminal_copies', ['copy_rule_id' => $rule->id, 'symbol' => $source, 'target_symbol' => 'EURUSD.a']);
        $this->assertDatabaseCount('terminal_commands', 1);
        $this->assertNull($this->claim($follower));
        $this->acceptOpen($owner, $follower);
        $this->reconcile($owner);
        $this->assertDatabaseHas('terminal_copies', ['copy_rule_id' => $rule->id, 'status' => 'open', 'follower_position_ref' => 'follower-position-1']);
        $this->assertSame(1, BillingUsage::where('user_id', $owner->id)->where('status', 'consumed')->count());
    }

    public function test_legacy_identity_copies_without_currency_metadata_keep_working(): void
    {
        [$owner, $master, $follower, $rule] = $this->scenario('EURUSD', 'EURUSD');
        $rule->update(['symbol_mappings' => null]);
        foreach ([$master, $follower] as $link) {
            $spec = $this->spec('EURUSD');
            unset($spec['base_currency'], $spec['quote_currency']);
            $link->snapshot->update(['symbols' => [$spec]]);
        }
        TerminalCopy::factory()->create(['user_id' => $owner->id, 'copy_rule_id' => $rule->id, 'source_position_ref' => 'master-position-1', 'symbol' => 'EURUSD', 'target_symbol' => null]);

        $this->reconcile($owner);

        $this->assertStringContainsString('|open|EURUSD|buy|50000|', $this->claim($follower));
    }

    public static function incompatibleTargets(): array
    {
        return ['missing base' => [['base_currency' => null]], 'missing quote' => [['quote_currency' => null]],
            'different underlying' => [['base_currency' => 'GBP']], 'different quote' => [['quote_currency' => 'JPY']],
            'different precision' => [['digits' => 4]], 'different contract' => [['contract_size' => '10000']]];
    }

    #[DataProvider('incompatibleTargets')]
    public function test_aliases_with_missing_or_incompatible_metadata_are_ignored_before_dispatch(array $changes): void
    {
        [$owner, , $follower, $rule] = $this->scenario(targetChanges: $changes);

        $this->reconcile($owner);

        $this->assertDatabaseHas('terminal_copies', ['copy_rule_id' => $rule->id, 'status' => 'ignored']);
        $this->assertDatabaseHas('audit_entries', ['user_id' => $owner->id, 'action' => 'terminal.copy_ignored']);
        $this->assertDatabaseCount('terminal_commands', 0);
        $this->assertNull($this->claim($follower));
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public static function changedOpenConfigurations(): array
    {
        return ['mapping changed' => ['mapping', 'symbol_mapping_changed'], 'payload changed' => ['payload', 'symbol_mapping_changed'],
            'metadata changed' => ['metadata', 'symbol_specification_mismatch']];
    }

    #[DataProvider('changedOpenConfigurations')]
    public function test_dispatch_rechecks_mapping_payload_and_metadata_before_reserving_quota(string $change, string $reason): void
    {
        [$owner, , $follower, $rule] = $this->scenario();
        $this->reconcile($owner);
        $open = TerminalCommand::sole();
        match ($change) {
            'mapping' => $rule->update(['symbol_mappings' => ['EURUSD' => ['master' => 'EURUSD', 'follower' => 'EURUSD.b']]]),
            'payload' => $open->update(['payload' => [...$open->payload, 'symbol' => 'EURUSD.b']]),
            'metadata' => $follower->snapshot->update(['symbols' => [$this->spec('EURUSD.a', ['digits' => 4])]]),
        };

        $this->assertNull($this->claim($follower));

        $this->assertDatabaseHas('terminal_commands', ['id' => $open->id, 'status' => 'cancelled', 'error_code' => $reason]);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public function test_existing_positions_keep_the_frozen_target_for_protection_partial_close_and_full_close(): void
    {
        [$owner, $master, $follower, $rule] = $this->scenario('EURUSD.m');
        $this->reconcile($owner);
        $this->claim($follower);
        $remote = $this->acceptOpen($owner, $follower);
        $rule->update(['symbol_mappings' => ['EURUSD' => ['master' => 'EURUSD.m', 'follower' => 'EURUSD.b']]]);
        $master->snapshot->update(['positions' => [$this->source('EURUSD.m', ['stop_loss' => '1.06000'])]]);

        $this->reconcile($owner);
        $this->assertStringContainsString('|amend|EURUSD.a|buy|0|9001|1.06000|', $this->claim($follower));

        $remote['stop_loss'] = '1.06000';
        $follower->snapshot->update(['positions' => [$remote]]);
        $this->reconcile($owner);
        $master->snapshot->update(['positions' => [$this->source('EURUSD.m', ['volume_micros' => 50000, 'stop_loss' => '1.06000'])]]);
        $this->reconcile($owner);
        $this->assertStringContainsString('|close|EURUSD.a|buy|30000|9001|', $this->claim($follower));
        $remote['volume_micros'] = 20000;
        $follower->snapshot->update(['positions' => [$remote]]);
        $this->reconcile($owner);
        $master->snapshot->update(['positions' => []]);
        $this->reconcile($owner);
        $this->assertStringContainsString('|close|EURUSD.a|buy|20000|9001|', $this->claim($follower));
        $follower->snapshot->update(['positions' => []]);
        $this->reconcile($owner);
        $this->assertDatabaseHas('terminal_copies', ['copy_rule_id' => $rule->id, 'symbol' => 'EURUSD.m', 'target_symbol' => 'EURUSD.a', 'status' => 'closed']);
        $this->assertSame(1, BillingUsage::where('user_id', $owner->id)->where('status', 'consumed')->count());
        $this->assertSame(1, TerminalCommand::where('kind', 'open')->count());
    }

    public function test_a_changed_master_symbol_on_the_same_position_reference_requires_review(): void
    {
        [$owner, $master, $follower, $rule] = $this->scenario();
        $this->reconcile($owner);
        $this->claim($follower);
        $this->acceptOpen($owner, $follower);
        $master->snapshot->update(['positions' => [$this->source('GBPUSD', ['stop_loss' => '1.20000'])]]);

        $this->reconcile($owner);

        $this->assertDatabaseHas('terminal_copies', ['copy_rule_id' => $rule->id, 'status' => 'needs_review', 'symbol' => 'EURUSD', 'target_symbol' => 'EURUSD.a']);
        $this->assertSame(0, TerminalCommand::whereIn('kind', ['close', 'amend'])->count());
    }
}
