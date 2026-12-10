<?php

namespace App\Trading\Terminal;

use App\Models\TerminalLink;
use App\Models\TerminalNettingAllocation;
use App\Models\TerminalNettingCommand;
use App\Models\TradingAccount;
use App\Services\Billing\Entitlements;
use App\Trading\MasterSources;
use App\Trading\TradingEnvironment;
use Brick\Math\BigInteger;

class NettingDelivery
{
    public function __construct(private NettingProof $proof, private NettingCoordinator $coordinator,
        private Entitlements $entitlements, private MasterSources $sources) {}

    /** The caller holds the owner and link row locks; the dispatch commits before leaving Laravel. */
    public function claim(TerminalLink $link): ?string
    {
        $link->unsetRelation('account')->unsetRelation('snapshot')->loadMissing(['account', 'snapshot']);
        $proof = $this->proof->data($link);
        if ($proof === null || ! ($link->snapshot->account_state['trade_allowed'] ?? false)
            || TerminalNettingCommand::where('terminal_link_id', $link->id)->whereIn('status', ['dispatched', 'unknown'])->exists()) {
            return null;
        }
        $command = TerminalNettingCommand::where('terminal_link_id', $link->id)->where('status', 'queued')
            ->orderByRaw("CASE kind WHEN 'close' THEN 0 ELSE 1 END")->orderBy('id')->with(['ledger', 'copy.rule'])->first();
        if (! $command) {
            return null;
        }
        $ledger = $command->ledger;
        if ($ledger->terminal_link_id !== $link->id || $ledger->user_id !== $link->user_id
            || $ledger->copy_rule_id !== $command->copy->copy_rule_id || $command->copy->user_id !== $link->user_id) {
            $this->proof->quarantine($ledger, 'netting_ownership_mismatch');

            return null;
        }
        if (($reason = $this->proof->reconcile($ledger, $link)) !== null) {
            return null;
        }
        if ($command->kind === 'open') {
            $master = TradingAccount::where('user_id', $link->user_id)->find($command->copy->rule->master_account_id);
            if (! $master || ! app(TradingEnvironment::class)->accountAllowed($master, app(TradingEnvironment::class)->forAccount($link->account))) {
                return null;
            }
            $bundle = $master ? $this->sources->terminal($master) : null;
            $source = $bundle ? collect($bundle['positions'])->firstWhere('position_ref', $command->copy->source_position_ref) : null;
            $reason = $source ? null : 'source_snapshot_unavailable';
            if ($source) {
                $result = $this->coordinator->opening($command->copy, $ledger, $link, $master, $bundle, $source);
                $reason = $result['reason'];
                $reason ??= $result['volume'] !== $command->requested_volume_micros
                    || $command->payload['rule_version'] !== $command->copy->rule->config_version ? 'configuration_changed' : null;
            }
            $reason ??= $this->entitlements->reserve($link->user_id, $command->copy->copy_rule_id, $this->proof->reference($command));
            if ($reason) {
                $command->update(['status' => 'cancelled', 'finished_at' => now(), 'error_code' => $reason]);
                $command->copy->update(['status' => 'ignored']);

                return null;
            }
        } elseif ($command->kind !== 'close' || $command->requested_volume_micros > $ledger->state['volume_micros']) {
            $this->proof->quarantine($ledger, 'netting_invalid_reduction');

            return null;
        } else {
            $master = TradingAccount::where('user_id', $link->user_id)->find($command->copy->rule->master_account_id);
            if (! $master || ! app(TradingEnvironment::class)->accountAllowed($master, app(TradingEnvironment::class)->forAccount($link->account))) {
                return null;
            }
            $bundle = $master ? $this->sources->terminal($master) : null;
            if ($bundle === null) {
                return null;
            }
            $source = collect($bundle['positions'])->firstWhere('position_ref', $command->copy->source_position_ref);
            $allocation = TerminalNettingAllocation::where('terminal_netting_ledger_id', $ledger->id)
                ->where('terminal_copy_id', $command->terminal_copy_id)->first();
            $spec = collect($link->snapshot->symbols)->firstWhere('name', $ledger->symbol);
            if (! $allocation || ! $spec || $command->copy->source_initial_volume_micros < 1
                || ($source && ($source['symbol'] !== $command->copy->symbol || $source['side'] !== $command->copy->side))) {
                return null;
            }
            $desired = $source ? BigInteger::of($allocation->initial_volume_micros)->multipliedBy($source['volume_micros'])
                ->quotient($command->copy->source_initial_volume_micros)->toInt() : 0;
            $desired = intdiv($desired, $spec['lot_step_micros']) * $spec['lot_step_micros'];
            if ($desired < $spec['min_lot_micros']) {
                $desired = 0;
            }
            $reduction = max(0, $allocation->volume_micros - $desired);
            if ($reduction !== $command->requested_volume_micros || $reduction > $spec['max_lot_micros']) {
                $command->update(['status' => 'cancelled', 'finished_at' => now(), 'error_code' => 'netting_reduction_changed']);

                return null;
            }
        }
        $state = $ledger->state;
        $issued = now()->getTimestampMs();
        $expires = now()->addSeconds(10);
        $payload = [...$command->payload, 'before_volume_micros' => $state['volume_micros'], 'position_ref' => $state['position_ref'],
            'ticket' => $state['ticket'], 'history_from_ms' => $proof['from_ms'], 'history_digest' => $this->proof->digest($proof, $ledger->symbol)];
        $command->update(['status' => 'dispatched', 'payload' => $payload, 'submitted_at' => now(), 'expires_at' => $expires]);

        return implode('|', ['NETCOMMAND', $command->command_id, $command->kind, $ledger->symbol, $payload['side'],
            $command->requested_volume_micros, $state['ticket'], $payload['stop_loss'], $payload['take_profit'], $ledger->magic,
            $issued, $expires->getTimestampMs(), $state['position_ref'], $state['volume_micros'], $proof['from_ms'], $payload['history_digest']]);
    }

    /** @return list<int> */
    public function pendingLinks(int $userId): array
    {
        return TerminalNettingCommand::where('user_id', $userId)->where('status', 'queued')->distinct()->pluck('terminal_link_id')->all();
    }
}
