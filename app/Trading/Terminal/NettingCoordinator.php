<?php

namespace App\Trading\Terminal;

use App\Models\AuditEntry;
use App\Models\CopyRule;
use App\Models\TerminalCopy;
use App\Models\TerminalLink;
use App\Models\TerminalNettingAllocation;
use App\Models\TerminalNettingCommand;
use App\Models\TerminalNettingLedger;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Trading\EconomicRisk;
use App\Trading\EconomicSnapshot;
use App\Trading\MasterSources;
use App\Trading\OpeningPolicy;
use App\Trading\PositionLimit;
use App\Trading\SymbolExposureLimit;
use App\Trading\TradingEnvironment;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Illuminate\Support\Str;

class NettingCoordinator
{
    public function __construct(private NettingProof $proof, private MasterSources $sources, private TerminalSymbolMapping $mapping,
        private EconomicRisk $risk, private EconomicSnapshot $economics, private Entitlements $entitlements,
        private OpeningPolicy $openingPolicy, private PositionLimit $positionLimit, private SymbolExposureLimit $symbolExposure) {}

    /** Caller holds the owner lock. Dedicated commands never enter the hedging command stream. */
    public function reconcile(int $userId): void
    {
        $links = TerminalLink::where('user_id', $userId)->with(['account', 'snapshot'])->get()->keyBy('trading_account_id');
        TerminalNettingCommand::where('user_id', $userId)->where('status', 'dispatched')->where('expires_at', '<', now())
            ->update(['status' => 'unknown', 'error_code' => 'receipt_missing']);
        foreach (TerminalNettingLedger::where('user_id', $userId)->orderBy('id')->get() as $ledger) {
            $link = $links->firstWhere('id', $ledger->terminal_link_id);
            if ($link) {
                $this->proof->reconcile($ledger, $link);
            }
        }
        foreach (CopyRule::where('user_id', $userId)->whereIn('follower_account_id', $links->keys())->orderBy('id')->get() as $rule) {
            $link = $links[$rule->follower_account_id];
            $proof = $this->proof->data($link);
            if ($proof === null || ! ($link->snapshot->account_state['trade_allowed'] ?? false)) {
                continue;
            }
            $master = TradingAccount::where('user_id', $userId)->find($rule->master_account_id);
            if (! $master || ! app(TradingEnvironment::class)->accountAllowed($master, app(TradingEnvironment::class)->forAccount($link->account))) {
                continue;
            }
            $bundle = $master ? $this->sources->terminal($master) : null;
            if ($bundle === null) {
                continue;
            }
            $sources = collect($bundle['positions'])->keyBy('position_ref');
            $ledgers = TerminalNettingLedger::where('copy_rule_id', $rule->id)->orderBy('id')->get();
            foreach ($ledgers as $ledger) {
                if ($ledger->status !== 'active' || $this->pending($ledger)) {
                    continue;
                }
                foreach (TerminalNettingAllocation::where('terminal_netting_ledger_id', $ledger->id)->where('volume_micros', '>', 0)->with('copy')->orderBy('id')->get() as $allocation) {
                    $source = $sources->get($allocation->copy->source_position_ref);
                    if ($source && ($source['side'] !== $allocation->copy->side || $source['symbol'] !== $allocation->copy->symbol)) {
                        $this->proof->quarantine($ledger, 'netting_source_identity_changed');
                        break;
                    }
                    $spec = collect($link->snapshot->symbols)->firstWhere('name', $ledger->symbol);
                    if (! $spec) {
                        continue;
                    }
                    $desired = $source ? BigInteger::of($allocation->initial_volume_micros)->multipliedBy($source['volume_micros'])
                        ->quotient($allocation->copy->source_initial_volume_micros)->toInt() : 0;
                    $desired = intdiv($desired, $spec['lot_step_micros']) * $spec['lot_step_micros'];
                    if ($desired < $spec['min_lot_micros']) {
                        $desired = 0;
                    }
                    $reduce = $allocation->volume_micros - $desired;
                    if ($reduce > 0) {
                        if (($reduce < $spec['min_lot_micros'] && $reduce !== $ledger->state['volume_micros'])
                            || ($ledger->state['volume_micros'] - $reduce > 0 && $spec['min_lot_micros'] > $ledger->state['volume_micros'] - $reduce)) {
                            continue;
                        }
                        $this->queue($ledger, $allocation->copy, 'close', $reduce, $ledger->state['stop_loss'], $ledger->state['take_profit']);
                        break;
                    }
                }
            }
            if (! config('terminal.netting_enabled', false)) {
                continue;
            }
            foreach ($sources as $ref => $source) {
                $pair = $this->mapping->forSource($rule, $source['symbol']);
                if (! $pair) {
                    continue;
                }
                $ledger = TerminalNettingLedger::where('terminal_link_id', $link->id)->where('symbol', $pair['follower'])->first();
                if (! $ledger) {
                    if (in_array($pair['follower'], $proof['pending_symbols'], true)
                        || collect($link->snapshot->positions)->contains('symbol', $pair['follower'])) {
                        continue;
                    }
                    $ledger = TerminalNettingLedger::create(['user_id' => $userId, 'terminal_link_id' => $link->id,
                        'copy_rule_id' => $rule->id, 'symbol' => $pair['follower'], 'magic' => null, 'status' => 'active',
                        'state' => $this->proof->baseline($proof, $pair['follower'])]);
                    abort_if($ledger->id > 147483647, 503, 'Spazio identificativi netting esaurito.');
                    $ledger->update(['magic' => 2000000000 + $ledger->id]);
                }
                if ($ledger->copy_rule_id !== $rule->id || $ledger->status !== 'active' || $this->pending($ledger)) {
                    continue;
                }
                $copy = TerminalCopy::firstOrCreate(['copy_rule_id' => $rule->id, 'source_position_ref' => (string) $ref],
                    ['user_id' => $userId, 'symbol' => $source['symbol'], 'target_symbol' => $pair['follower'], 'side' => $source['side'],
                        'source_initial_volume_micros' => $source['volume_micros']])->refresh();
                if ($copy->status !== 'observing') {
                    continue;
                }
                $sized = $this->opening($copy, $ledger, $link, $master, $bundle, $source);
                if ($sized['reason']) {
                    $copy->update(['status' => 'ignored']);
                    AuditEntry::create(['user_id' => $userId, 'action' => 'terminal.netting_open_ignored',
                        'context' => ['copy_id' => $copy->id, 'reason' => $sized['reason']]]);

                    continue;
                }
                $this->queue($ledger, $copy, 'open', $sized['volume'], $source['stop_loss'], $source['take_profit']);
            }
        }
    }

    /** Shared planning/dispatch gates; economic sizing is recomputed against the current follower snapshot. */
    public function opening(TerminalCopy $copy, TerminalNettingLedger $ledger, TerminalLink $link, TradingAccount $master, array $bundle, array $source): array
    {
        $rule = $copy->rule;
        $owner = User::findOrFail($link->user_id);
        $reason = ! config('terminal.netting_enabled', false) ? 'netting_disabled' : null;
        $reason ??= $owner->admin_copy_paused ? 'admin_copy_pause' : ($owner->copy_paused ? 'global_pause' : null);
        $reason ??= ! $rule->enabled ? 'rule_disabled' : null;
        $reason ??= ($master->status !== 'active' || $link->account->status !== 'active') ? 'account_paused' : null;
        $reason ??= $source['symbol'] !== $copy->symbol || $source['side'] !== $copy->side
            || $source['volume_micros'] !== $copy->source_initial_volume_micros ? 'configuration_changed' : null;
        $reason ??= $source['opened_at'] < max($rule->created_at->getTimestampMs(), now()->subSeconds(30)->getTimestampMs())
            || $source['opened_at'] > now()->addSeconds(5)->getTimestampMs() ? 'stale_or_preexisting_position' : null;
        $pair = $this->mapping->forSource($rule, $source['symbol']);
        $sourceSpec = collect($bundle['symbols'])->firstWhere('name', $source['symbol']);
        $targetSpec = collect($link->snapshot->symbols)->firstWhere('name', $ledger->symbol);
        $reason ??= ! $pair || $pair['follower'] !== $ledger->symbol || $copy->target_symbol !== $ledger->symbol || ! $sourceSpec || ! $targetSpec
            || ! $this->mapping->compatible($sourceSpec, $targetSpec, $pair['canonical'], $source['symbol'], $ledger->symbol) ? 'symbol_specification_mismatch' : null;
        if ($ledger->state['volume_micros'] > 0 && ($source['side'] !== $ledger->state['side']
            || ! BigDecimal::of($source['stop_loss'])->isEqualTo($ledger->state['stop_loss'])
            || ! BigDecimal::of($source['take_profit'])->isEqualTo($ledger->state['take_profit']))) {
            $reason ??= 'netting_allocation_conflict';
        }
        $reason ??= $this->openingPolicy->rejection($rule, $source['side']);
        $reason ??= $this->positionLimit->rejection($link->account, fn (int $maximum): int => max(0, count($link->snapshot->positions) - ($ledger->state['volume_micros'] > 0 ? 1 : 0)));
        if ($reason) {
            return ['reason' => $reason, 'volume' => null];
        }
        $result = $this->risk->opening($rule, $master, $link->account, $copy->source_initial_volume_micros, 1000000, 1000000,
            $targetSpec['lot_step_micros'], $this->economics->terminalInstrument($targetSpec, $link->snapshot->observed_at), $copy->side, $source['stop_loss']);
        if ($result['reason']) {
            return ['reason' => $result['reason'], 'volume' => null];
        }
        $volume = $result['rounded'];
        if ($volume->isLessThan($targetSpec['min_lot_micros']) || $volume->isGreaterThan($targetSpec['max_lot_micros']) || $volume->isGreaterThan($link->account->max_order_micros)) {
            return ['reason' => 'volume_limit', 'volume' => null];
        }
        $volume = $volume->toInt();
        if (collect($link->snapshot->positions)->sum('volume_micros') + $volume > $link->account->max_exposure_micros) {
            return ['reason' => 'max_exposure_exceeded', 'volume' => null];
        }
        $reason = $this->symbolExposure->rejection($link->account, $volume, fn (int $budget): int => $ledger->state['volume_micros']);

        return ['reason' => $reason, 'volume' => $reason ? null : $volume];
    }

    public function receipt(TerminalLink $link, array $receipt): bool
    {
        $command = TerminalNettingCommand::where('terminal_link_id', $link->id)->where('command_id', $receipt['command_id'])->first();
        if (! $command) {
            return false;
        }
        abort_unless($command->submitted_at !== null, 422, 'Ricevuta netting per comando non consegnato.');
        $link->unsetRelation('snapshot')->loadMissing('snapshot');
        $proofReason = $this->proof->reconcile($command->ledger, $link);
        $command->refresh();
        if (in_array($command->status, ['dispatched', 'unknown'], true)) {
            if ($receipt['status'] === 'rejected' && $command->confirmed_volume_micros === 0 && $proofReason === null) {
                if ($command->kind === 'open') {
                    $this->entitlements->release($link->user_id, $this->proof->reference($command));
                }
                $command->update(['status' => 'rejected', 'finished_at' => now(), 'error_code' => $receipt['error_code']]);
                if ($command->kind === 'open') {
                    $command->copy->update(['status' => 'rejected']);
                }
            } else {
                $command->update(['status' => 'unknown', 'error_code' => 'netting_waiting_history_proof']);
            }
        }

        return true;
    }

    private function pending(TerminalNettingLedger $ledger): bool
    {
        return TerminalNettingCommand::where('terminal_netting_ledger_id', $ledger->id)->whereIn('status', ['queued', 'dispatched', 'unknown'])->exists();
    }

    private function queue(TerminalNettingLedger $ledger, TerminalCopy $copy, string $kind, int $volume, string $stopLoss, string $takeProfit): void
    {
        TerminalNettingCommand::create(['user_id' => $ledger->user_id, 'terminal_link_id' => $ledger->terminal_link_id,
            'terminal_netting_ledger_id' => $ledger->id, 'terminal_copy_id' => $copy->id, 'command_id' => (string) Str::uuid(),
            'kind' => $kind, 'requested_volume_micros' => $volume, 'payload' => ['side' => $copy->side, 'stop_loss' => $stopLoss,
                'take_profit' => $takeProfit, 'rule_version' => $copy->rule->config_version]]);
    }
}
