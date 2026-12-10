<?php

namespace Tests\Feature;

use App\Models\CopyRule;
use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Trading\Terminal\MasterEventJournal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TerminalMasterEventJournalTest extends TestCase
{
    use RefreshDatabase;

    private function terminal(): array
    {
        $this->freezeTime();
        $token = 'dt_'.str_repeat('a', 64);

        return [TerminalLink::factory()->online()->create(['token_hash' => hash('sha256', $token)]), $token];
    }

    private function snapshot(TerminalLink $link, int $sequence = 1): array
    {
        return ['session_id' => 'journal-native-session-1', 'sequence' => $sequence, 'observed_at' => now()->getTimestampMs(),
            'account' => ['platform' => $link->platform, 'login' => $link->login, 'server' => $link->server, 'demo' => true, 'hedged' => true, 'connected' => true, 'trade_allowed' => true, 'currency' => 'EUR'],
            'symbols' => [['name' => 'EURUSD', 'min_lot_micros' => 10000, 'max_lot_micros' => 100000000, 'lot_step_micros' => 10000, 'contract_size' => '100000', 'digits' => 5]],
            'positions' => [], 'receipts' => [], 'continuity_ok' => true];
    }

    private function event(string $stream, int $sequence, string $kind = 'open', array $changes = []): array
    {
        $event = array_replace(['sequence' => $sequence, 'kind' => $kind, 'position_ref' => '10001', 'ticket' => '10001', 'symbol' => 'EURUSD', 'side' => 'buy',
            'volume_micros' => $kind === 'close' ? 0 : 10000, 'occurred_at' => now()->getTimestampMs(), 'stop_loss' => '0', 'take_profit' => '0'], $changes);
        $event['event_id'] = MasterEventJournal::fingerprint($stream, $event);

        return $event;
    }

    public function test_durable_journal_acknowledges_after_storage_and_replays_across_http_sequences(): void
    {
        [$link,$token] = $this->terminal();
        $stream = (string) Str::uuid();
        $data = $this->snapshot($link);
        $data['event_journal'] = ['stream_id' => $stream, 'capture_complete' => true, 'events' => [$this->event($stream, 1), $this->event($stream, 2, 'close')]];
        $expected = "OK|1|\nNONE\nDUPLIKATSEQUENCE|$stream|2";
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertOk()->assertContent($expected);
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertOk()->assertContent($expected);
        $data['sequence'] = 2;
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertOk()->assertContent("OK|2|\nNONE\nDUPLIKATSEQUENCE|$stream|2");
        $this->assertDatabaseCount('terminal_master_events', 2);
        $this->assertDatabaseHas('terminal_event_streams', ['terminal_link_id' => $link->id, 'last_sequence' => 2, 'capture_complete' => true]);
        $this->assertSame([$link->user_id], DB::table('terminal_master_events')->distinct()->pluck('user_id')->all());
    }

    public function test_a_trade_opened_and_closed_between_snapshots_is_preserved_without_late_orders_or_quota(): void
    {
        [$link,$token] = $this->terminal();
        $follower = TerminalLink::factory()->online()->create(['user_id' => $link->user_id]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $follower->id]);
        CopyRule::create(['user_id' => $link->user_id, 'master_account_id' => $link->trading_account_id, 'follower_account_id' => $follower->trading_account_id, 'symbols' => ['EURUSD']]);
        $stream = (string) Str::uuid();
        $data = $this->snapshot($link);
        $data['event_journal'] = ['stream_id' => $stream, 'capture_complete' => true, 'events' => [$this->event($stream, 1), $this->event($stream, 2, 'deal'), $this->event($stream, 3, 'close')]];
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertOk();
        $this->assertDatabaseCount('terminal_master_events', 3);
        foreach (['terminal_commands', 'terminal_netting_commands', 'terminal_copies', 'billing_usages'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_invalid_fingerprint_gap_and_conflicting_replay_roll_back_the_whole_ingress(): void
    {
        [$link,$token] = $this->terminal();
        $stream = (string) Str::uuid();
        $data = $this->snapshot($link);
        $data['event_journal'] = ['stream_id' => $stream, 'capture_complete' => true, 'events' => [$this->event($stream, 2)]];
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertStatus(409);
        $this->assertDatabaseCount('terminal_event_streams', 0);
        $data['event_journal']['events'] = [$this->event($stream, 1)];
        $data['event_journal']['events'][0]['event_id'] = str_repeat('0', 64);
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertUnprocessable();
        $this->assertDatabaseCount('terminal_master_events', 0);
        $data['event_journal']['events'] = [$this->event($stream, 1)];
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertOk();
        $data['sequence'] = 2;
        $data['event_journal']['events'] = [$this->event($stream, 1, changes: ['volume_micros' => 20000])];
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertStatus(409);
        $this->assertDatabaseCount('terminal_master_events', 1);
        $this->assertSame(1, $link->fresh()->last_sequence);
    }

    public function test_source_stream_names_are_isolated_by_authenticated_tenant(): void
    {
        [$link,$token] = $this->terminal();
        $otherToken = 'dt_'.str_repeat('b', 64);
        $other = TerminalLink::factory()->online()->create(['token_hash' => hash('sha256', $otherToken)]);
        $stream = (string) Str::uuid();
        foreach ([[$link, $token], [$other, $otherToken]] as [$owner,$credential]) {
            $data = $this->snapshot($owner);
            $data['event_journal'] = ['stream_id' => $stream, 'capture_complete' => true, 'events' => [$this->event($stream, 1)]];
            $this->withToken($credential)->postJson('/api/terminal/v1/exchange', $data)->assertOk();
        }
        $this->assertDatabaseCount('terminal_event_streams', 2);
        $this->assertDatabaseCount('terminal_master_events', 2);
        $this->assertSame(1, DB::table('terminal_master_events')->where('user_id', $link->user_id)->count());
        $this->assertSame(1, DB::table('terminal_master_events')->where('user_id', $other->user_id)->count());
    }

    public function test_legacy_exchange_remains_two_lines_and_capture_gaps_are_sticky(): void
    {
        [$link,$token] = $this->terminal();
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $this->snapshot($link))->assertOk()->assertContent("OK|1|\nNONE");
        $stream = (string) Str::uuid();
        $data = $this->snapshot($link, 2);
        $data['event_journal'] = ['stream_id' => $stream, 'capture_complete' => false, 'events' => []];
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertOk();
        $data['sequence'] = 3;
        $data['event_journal']['capture_complete'] = true;
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertOk();
        $this->assertDatabaseHas('terminal_event_streams', ['stream_id' => $stream, 'capture_complete' => false, 'last_sequence' => 0]);
    }

    public function test_bounded_pages_acknowledge_only_committed_contiguous_prefixes(): void
    {
        [$link, $token] = $this->terminal();
        $stream = (string) Str::uuid();
        $data = $this->snapshot($link);
        $events = array_map(fn (int $sequence): array => $this->event($stream, $sequence), range(1, 33));
        $data['event_journal'] = ['stream_id' => $stream, 'capture_complete' => true, 'events' => $events];
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertUnprocessable();
        $this->assertDatabaseCount('terminal_master_events', 0);
        $data['event_journal']['events'] = array_slice($events, 0, 32);
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertOk()->assertSeeText('DUPLIKATSEQUENCE|'.$stream.'|32');
        $data['sequence'] = 2;
        $data['event_journal']['events'] = array_slice($events, 31);
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertOk()->assertSeeText('DUPLIKATSEQUENCE|'.$stream.'|33');
        $this->assertDatabaseCount('terminal_master_events', 33);
        $this->assertDatabaseHas('terminal_event_streams', ['terminal_link_id' => $link->id, 'last_sequence' => 33]);
    }

    public function test_rollback_cannot_discard_persisted_master_events(): void
    {
        [$link, $token] = $this->terminal();
        $stream = (string) Str::uuid();
        $data = $this->snapshot($link);
        $data['event_journal'] = ['stream_id' => $stream, 'capture_complete' => true, 'events' => [$this->event($stream, 1)]];
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertOk();
        $migration = require database_path('migrations/2026_12_10_115345_create_terminal_master_event_journal_tables.php');
        try {
            $migration->down();
            $this->fail('Rollback must preserve master evidence.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('must be preserved', $exception->getMessage());
        }
        $this->assertDatabaseCount('terminal_master_events', 1);
    }

    #[DataProvider('badMetadata')]
    public function test_journal_validation_rejects_noncanonical_types_and_unknown_fields(string $field, mixed $value): void
    {
        [$link,$token] = $this->terminal();
        $stream = (string) Str::uuid();
        $data = $this->snapshot($link);
        $data['event_journal'] = ['stream_id' => $stream, 'capture_complete' => true, 'events' => [$this->event($stream, 1)]];
        data_set($data, $field, $value);
        $this->withToken($token)->postJson('/api/terminal/v1/exchange', $data)->assertUnprocessable();
        $this->assertDatabaseCount('terminal_master_events', 0);
    }

    public static function badMetadata(): array
    {
        return [['event_journal.events.0.sequence', true], ['event_journal.events.0.sequence', '1'], ['event_journal.events.0.volume_micros', 10000.5],
            ['event_journal.capture_complete', 1], ['event_journal.events.0.user_id', 123], ['event_journal.events.0.stop_loss', 0],
            ['event_journal.events.0.kind', 'execute'], ['event_journal.events.0.sequence', 9007199254740992],
            ['event_journal.events.0.volume_micros', 0], ['event_journal.events.0.kind', 'close']];
    }
}
