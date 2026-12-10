<?php

namespace App\Http\Controllers;

use App\Http\Requests\TerminalExchangeRequest;
use App\Models\TerminalCommand;
use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Trading\EconomicSnapshot;
use App\Trading\PositionSlices;
use App\Trading\Terminal\MasterEventJournal;
use App\Trading\Terminal\NettingCoordinator;
use App\Trading\Terminal\TerminalCoordinator;
use App\Trading\Terminal\TerminalDelivery;
use App\Trading\TradingEnvironment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class TerminalExchangeController extends Controller
{
    public function __invoke(TerminalExchangeRequest $request, TerminalCoordinator $coordinator, TerminalDelivery $delivery, Entitlements $entitlements): Response
    {
        $data = $request->validated();
        $data['sequence'] = (int) $data['sequence'];
        $data['observed_at'] = (int) $data['observed_at'];
        $data['continuity_ok'] = (bool) $data['continuity_ok'];
        foreach (['demo', 'hedged', 'connected', 'trade_allowed'] as $field) {
            $data['account'][$field] = (bool) $data['account'][$field];
        }
        foreach ($data['positions'] as &$position) {
            foreach (['volume_micros', 'opened_at', 'magic'] as $field) {
                $position[$field] = (int) $position[$field];
            }
        }
        unset($position);
        foreach ($data['symbols'] as &$symbol) {
            foreach (['min_lot_micros', 'max_lot_micros', 'lot_step_micros', 'digits'] as $field) {
                $symbol[$field] = (int) $symbol[$field];
            }
            if (is_array($symbol['economics'] ?? null)) {
                $symbol['economics']['linear'] = (bool) $symbol['economics']['linear'];
            }
        }
        unset($symbol);
        if (is_array($data['netting_proof'] ?? null)) {
            $data['netting_proof']['version'] = (int) $data['netting_proof']['version'];
            $data['netting_proof']['complete'] = (bool) $data['netting_proof']['complete'];
            foreach (['from_ms', 'to_ms'] as $field) {
                $data['netting_proof'][$field] = (int) $data['netting_proof'][$field];
            }
            foreach ($data['netting_proof']['deals'] as &$deal) {
                foreach (['volume_micros', 'magic', 'time_ms'] as $field) {
                    $deal[$field] = (int) $deal[$field];
                }
            }
            unset($deal);
        }
        $authenticated = $request->attributes->get('terminal_link');
        $hash = hash('sha256', $request->getContent());
        $text = DB::transaction(function () use ($data, $authenticated, $hash, $coordinator, $delivery, $entitlements): string {
            User::whereKey($authenticated->user_id)->lockForUpdate()->firstOrFail();
            $link = TerminalLink::whereKey($authenticated->id)->lockForUpdate()->firstOrFail();
            abort_unless($link->status !== 'revoked' && hash_equals($link->token_hash, $authenticated->token_hash), 401, 'Credenziale terminale revocata.');
            foreach (['platform', 'login', 'server'] as $field) {
                abort_unless((string) $link->$field === (string) $data['account'][$field], 403, 'Identità del terminale non corrispondente.');
            }
            $environment = $data['account']['demo'] ? 'demo' : 'live';
            abort_unless(app(TradingEnvironment::class)->enabled($environment) && ($environment === 'demo' || ($data['account']['live_opt_in'] ?? false) === true), 403, 'Ambiente live non autorizzato.');
            $mode = $link->account->mode;
            abort_unless($mode === 'terminal_pending' || $mode === 'terminal_'.$environment, 409, 'Ambiente del collegamento cambiato: ricollegare il terminale.');
            abort_if(abs(now()->getTimestampMs() - $data['observed_at']) > 30000, 422, 'Clock o snapshot terminale non aggiornato.');
            if ($link->session_id && $link->session_id !== $data['session_id']) {
                abort_if($link->lease_expires_at?->isFuture(), 409, 'Un altro EA gestisce già questo collegamento.');
            } elseif ($link->session_id === $data['session_id']) {
                if ($link->last_sequence === $data['sequence']) {
                    abort_unless($link->last_request_hash && hash_equals($link->last_request_hash, $hash), 409, 'Replay con contenuto differente.');

                    return $link->last_response;
                }
                abort_if($data['sequence'] < $link->last_sequence, 409, 'Sequenza terminale obsoleta.');
            }
            $sourcePositions = $data['continuity_ok'] ? app(PositionSlices::class)->expand($link->trading_account_id, $data['positions'], false) : null;
            TerminalSnapshot::updateOrCreate(['terminal_link_id' => $link->id], [
                'account_state' => $data['account'], 'symbols' => $data['symbols'], 'positions' => $data['positions'],
                'source_positions' => $sourcePositions,
                'netting_proof' => $data['netting_proof'] ?? null,
                'continuity_ok' => $data['continuity_ok'], 'observed_at' => CarbonImmutable::createFromTimestampMs($data['observed_at']),
            ]);
            $link->update(['session_id' => $data['session_id'], 'lease_expires_at' => now()->addSeconds(15),
                'last_seen_at' => now(), 'status' => $data['account']['connected'] ? 'online' : 'offline']);
            $link->account->update(['mode' => 'terminal_'.$environment, 'currency' => $data['account']['currency'],
                'account_type' => $data['account']['hedged'] ? 'HEDGED' : 'NETTED']);
            $eventAcknowledgement = isset($data['event_journal']) ? app(MasterEventJournal::class)->ingest($link, $data['event_journal']) : null;
            $link->account->forceFill(['economic_snapshot' => app(EconomicSnapshot::class)->terminal($link->account,
                $data['account'], CarbonImmutable::createFromTimestampMs($data['observed_at']))])->save();
            $ack = '';
            foreach ($data['receipts'] as $receipt) {
                if (app(NettingCoordinator::class)->receipt($link, $receipt)) {
                    $ack = $receipt['command_id'];

                    continue;
                }
                $command = TerminalCommand::where('terminal_link_id', $link->id)->where('command_id', $receipt['command_id'])->firstOrFail();
                abort_unless($command->submitted_at !== null, 422, 'Ricevuta per comando non consegnato.');
                if ($receipt['status'] === 'filled' && $command->kind === 'open') {
                    abort_unless($receipt['volume_micros'] > 0 && $receipt['volume_micros'] <= $command->requested_volume_micros, 422, 'Volume eseguito non valido.');
                }
                if (in_array($command->status, ['dispatched', 'unknown'], true)) {
                    if ($receipt['status'] === 'rejected' && $command->kind === 'open') {
                        $entitlements->release($link->user_id, 'terminal:copy:'.$command->terminal_copy_id.':open');
                    }
                    $command->update(['status' => $receipt['status'] === 'rejected' ? 'rejected' : 'unknown',
                        'payload' => $receipt['status'] === 'filled' ? [...$command->payload, 'receipt_ticket' => $receipt['ticket'], 'receipt_volume_micros' => $receipt['volume_micros'] !== null ? (int) $receipt['volume_micros'] : null] : $command->payload,
                        'error_code' => $receipt['status'] === 'filled' ? 'filled_receipt_waiting_snapshot' : ($receipt['error_code'] ?? 'agent_result_unknown'),
                        'finished_at' => $receipt['status'] === 'rejected' ? now() : null,
                        'receipt_at_ms' => $command->receipt_at_ms ?? now()->getTimestampMs()]);
                }
                $ack = $command->command_id;
            }
            $coordinator->reconcile($link->user_id);
            $line = $delivery->claim($link) ?? 'NONE';
            $text = 'OK|'.$data['sequence'].'|'.$ack."\n".$line;
            if ($eventAcknowledgement !== null) {
                $text .= "\nDUPLIKATSEQUENCE|".$data['event_journal']['stream_id'].'|'.$eventAcknowledgement;
            }
            $link->update(['last_sequence' => $data['sequence'], 'last_request_hash' => $hash, 'last_response' => $text]);

            return $text;
        }, 3);

        return response($text, 200, $delivery->headers($authenticated));
    }
}
