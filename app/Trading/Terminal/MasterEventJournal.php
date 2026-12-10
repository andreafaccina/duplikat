<?php

namespace App\Trading\Terminal;

use App\Models\TerminalLink;
use App\Trading\TradingEnvironment;
use Illuminate\Support\Facades\DB;

class MasterEventJournal
{
    /** Caller holds the owner and link locks. Observations never submit or replay trading orders. */
    public function ingest(TerminalLink $link, array $journal): int
    {
        $environment = app(TradingEnvironment::class)->forAccount($link->account);
        abort_unless($environment !== null && $link->account->user_id === $link->user_id, 403, 'Ambiente del journal non autorizzato.');
        $query = DB::table('terminal_event_streams')->where('terminal_link_id', $link->id)->where('stream_id', $journal['stream_id']);
        $stream = (clone $query)->lockForUpdate()->first();
        if ($stream === null) {
            abort_unless($journal['events'] === [] || $journal['events'][0]['sequence'] === 1, 409, 'Inizio journal non contiguo.');
            $id = DB::table('terminal_event_streams')->insertGetId(['user_id' => $link->user_id, 'trading_account_id' => $link->trading_account_id,
                'terminal_link_id' => $link->id, 'stream_id' => $journal['stream_id'], 'environment' => $environment,
                'last_sequence' => 0, 'capture_complete' => $journal['capture_complete'], 'created_at' => now(), 'updated_at' => now()]);
            $stream = DB::table('terminal_event_streams')->where('id', $id)->first();
        }
        abort_unless((int) $stream->user_id === $link->user_id && (int) $stream->trading_account_id === $link->trading_account_id
            && $stream->environment === $environment, 403, 'Proprietario o ambiente del journal differente.');
        $existing = DB::table('terminal_master_events')->where('terminal_event_stream_id', $stream->id)
            ->whereIn('sequence', array_column($journal['events'], 'sequence'))->pluck('event_id', 'sequence');
        $last = (int) $stream->last_sequence;
        $previous = null;
        $rows = [];
        foreach ($journal['events'] as $event) {
            abort_unless($previous === null || $event['sequence'] === $previous + 1, 409, 'Batch journal fuori sequenza.');
            $previous = $event['sequence'];
            $fingerprint = self::fingerprint($journal['stream_id'], $event);
            abort_unless(hash_equals($fingerprint, $event['event_id']), 422, 'Prova serializzata del journal non valida.');
            if ($event['sequence'] <= $last) {
                abort_unless(isset($existing[$event['sequence']]) && hash_equals($existing[$event['sequence']], $fingerprint), 409, 'Replay journal con contenuto differente.');

                continue;
            }
            abort_unless($event['sequence'] === $last + 1, 409, 'Journal incompleto: manca una sequenza.');
            $rows[] = ['terminal_event_stream_id' => $stream->id, 'user_id' => $link->user_id, 'trading_account_id' => $link->trading_account_id,
                'terminal_link_id' => $link->id, 'sequence' => $event['sequence'], 'event_id' => $fingerprint, 'kind' => $event['kind'],
                'position_ref' => $event['position_ref'], 'captured_at_ms' => $event['occurred_at'],
                'payload' => json_encode($event, JSON_THROW_ON_ERROR), 'created_at' => now()];
            $last = $event['sequence'];
        }
        if ($rows !== []) {
            DB::table('terminal_master_events')->insert($rows);
        }
        DB::table('terminal_event_streams')->where('id', $stream->id)->update(['last_sequence' => $last,
            'capture_complete' => (bool) $stream->capture_complete && $journal['capture_complete'], 'updated_at' => now()]);

        return $last;
    }

    public static function fingerprint(string $stream, array $event): string
    {
        return hash('sha256', implode('|', ['EV1', $stream, $event['sequence'], $event['kind'], $event['position_ref'], $event['ticket'],
            $event['symbol'], $event['side'], $event['volume_micros'], $event['occurred_at'], $event['stop_loss'], $event['take_profit']]));
    }
}
