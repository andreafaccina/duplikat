<?php

namespace App\Trading\Terminal;

use App\Models\TerminalLink;
use App\Models\TerminalNettingAllocation;
use App\Models\TerminalNettingCommand;
use App\Models\TerminalNettingLedger;
use App\Services\Billing\Entitlements;
use App\Trading\TradingEnvironment;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

class NettingProof
{
    public function __construct(private Entitlements $entitlements) {}

    public function data(TerminalLink $link): ?array
    {
        $snapshot = $link->snapshot;
        $proof = $snapshot?->netting_proof;
        if ($link->platform !== 'mt5' || $link->account->account_type !== 'NETTED' || ! app(TradingEnvironment::class)->accountAllowed($link->account)
            || ($snapshot?->account_state['demo'] ?? true) !== (app(TradingEnvironment::class)->forAccount($link->account) === 'demo')
            || $link->status !== 'online' || ! $link->lease_expires_at?->isFuture() || ! $snapshot?->continuity_ok
            || ! $snapshot->observed_at->gt(now()->subSeconds(30)) || ! ($snapshot->account_state['connected'] ?? false)
            || ! is_array($proof) || ($proof['version'] ?? null) !== 1 || ($proof['complete'] ?? null) !== true
            || ! is_int($proof['from_ms'] ?? null) || ! is_int($proof['to_ms'] ?? null)
            || $proof['from_ms'] > $proof['to_ms'] || $proof['from_ms'] < 1
            || abs($proof['to_ms'] - $snapshot->observed_at->getTimestampMs()) > 5000
            || ! is_array($proof['deals'] ?? null) || count($proof['deals']) > 2000 || ! is_array($proof['pending_symbols'] ?? null)) {
            return null;
        }

        return $proof;
    }

    public function digest(array $proof, string $symbol): string
    {
        $ids = array_map(fn (array $deal): string => $deal['id'], array_values(array_filter($proof['deals'], fn (array $deal): bool => $deal['symbol'] === $symbol)));
        sort($ids, SORT_STRING);

        return hash('sha256', 'NET1,'.implode(',', $ids));
    }

    public function baseline(array $proof, string $symbol): array
    {
        $times = [];
        $hashes = [];
        foreach ($proof['deals'] as $deal) {
            if ($deal['symbol'] === $symbol) {
                $times[$deal['id']] = $deal['time_ms'];
                $hashes[$deal['id']] = $this->dealHash($deal);
            }
        }

        return ['position_ref' => '0', 'ticket' => '0', 'side' => null, 'volume_micros' => 0, 'stop_loss' => '0', 'take_profit' => '0',
            'checked_ms' => $proof['to_ms'], 'deal_hashes' => $hashes, 'seen_deal_times' => $times, 'seen_deals' => array_values(array_map(fn (array $deal): string => $deal['id'],
                array_filter($proof['deals'], fn (array $deal): bool => $deal['symbol'] === $symbol)))];
    }

    /** The caller holds the owner's row lock. History proves executions; receipts alone never allocate volume. */
    public function reconcile(TerminalNettingLedger $ledger, TerminalLink $link): ?string
    {
        if ($ledger->status === 'quarantined') {
            return $ledger->state['reason'] ?? 'netting_quarantined';
        }
        try {
            return DB::transaction(fn (): ?string => $this->verifyAndApply($ledger, $link));
        } catch (NettingProofViolation $violation) {
            $ledger->refresh();

            return $this->quarantine($ledger, $violation->getMessage());
        }
    }

    private function verifyAndApply(TerminalNettingLedger $ledger, TerminalLink $link): ?string
    {
        $proof = $this->data($link);
        $state = $ledger->state;
        if ($proof === null) {
            return 'netting_proof_unavailable';
        }
        if ($proof['from_ms'] > $state['checked_ms']) {
            throw new NettingProofViolation('netting_history_gap');
        }
        if (in_array($ledger->symbol, $proof['pending_symbols'], true)) {
            throw new NettingProofViolation('netting_foreign_pending_order');
        }
        $deals = array_values(array_filter($proof['deals'], fn (array $deal): bool => $deal['symbol'] === $ledger->symbol));
        $currentTimes = [];
        $currentHashes = [];
        foreach ($deals as $deal) {
            if ($deal['time_ms'] < $proof['from_ms'] || $deal['time_ms'] > $proof['to_ms'] + 5000) {
                return 'netting_history_inconsistent';
            }
            $currentTimes[$deal['id']] = $deal['time_ms'];
            $currentHashes[$deal['id']] = $this->dealHash($deal);
            if (isset($state['deal_hashes'][$deal['id']]) && ! hash_equals($state['deal_hashes'][$deal['id']], $currentHashes[$deal['id']])) {
                throw new NettingProofViolation('netting_deal_content_changed');
            }
        }
        foreach ($state['seen_deal_times'] ?? [] as $id => $time) {
            if ($time >= $proof['from_ms'] && ! array_key_exists($id, $currentTimes)) {
                return 'netting_history_inconsistent';
            }
        }
        usort($deals, fn (array $a, array $b): int => [$a['time_ms'], strlen($a['id']), $a['id']] <=> [$b['time_ms'], strlen($b['id']), $b['id']]);
        $seen = array_fill_keys($state['seen_deals'], true);
        foreach ($deals as $deal) {
            if (isset($seen[$deal['id']])) {
                continue;
            }
            $command = TerminalNettingCommand::where('terminal_netting_ledger_id', $ledger->id)
                ->whereIn('status', ['dispatched', 'unknown'])->get()->first(fn (TerminalNettingCommand $candidate): bool => str_starts_with($deal['comment'], 'DN:'.substr($candidate->command_id, 0, 24)));
            $protective = in_array($deal['reason'], ['sl', 'tp', 'so'], true) && $deal['entry'] === 'out'
                && $deal['position_ref'] === $state['position_ref'];
            if ((int) $deal['magic'] !== $ledger->magic || (! $command && ! $protective)
                || ! in_array($deal['entry'], ['in', 'out'], true)
                || ($state['position_ref'] !== '0' && $deal['position_ref'] !== $state['position_ref'])) {
                throw new NettingProofViolation('netting_foreign_deal');
            }
            if ($deal['entry'] === 'in') {
                if (! $command || $command->kind !== 'open' || $deal['side'] !== $command->payload['side']
                    || ($state['volume_micros'] > 0 && $state['side'] !== $deal['side'])) {
                    throw new NettingProofViolation('netting_unexpected_increase');
                }
                $state['position_ref'] = $deal['position_ref'];
                $state['side'] = $deal['side'];
                $state['stop_loss'] = $command->payload['stop_loss'];
                $state['take_profit'] = $command->payload['take_profit'];
                $state['volume_micros'] += $deal['volume_micros'];
                $allocation = TerminalNettingAllocation::firstOrCreate(['terminal_copy_id' => $command->terminal_copy_id],
                    ['terminal_netting_ledger_id' => $ledger->id]);
                $allocation->increment('volume_micros', $deal['volume_micros']);
                $allocation->increment('initial_volume_micros', $deal['volume_micros']);
                $this->entitlements->consume($ledger->user_id, $this->reference($command));
            } else {
                if ($deal['volume_micros'] > $state['volume_micros'] || $deal['side'] === $state['side'] || ($command && $command->kind !== 'close')) {
                    throw new NettingProofViolation('netting_unexpected_reduction');
                }
                if ($command) {
                    $allocation = TerminalNettingAllocation::where('terminal_copy_id', $command->terminal_copy_id)->firstOrFail();
                    if ($deal['volume_micros'] > $allocation->volume_micros) {
                        throw new NettingProofViolation('netting_allocation_mismatch');
                    }
                    $allocation->decrement('volume_micros', $deal['volume_micros']);
                } else {
                    $remaining = $deal['volume_micros'];
                    foreach (TerminalNettingAllocation::where('terminal_netting_ledger_id', $ledger->id)->orderByDesc('id')->get() as $allocation) {
                        $take = min($remaining, $allocation->volume_micros);
                        $allocation->decrement('volume_micros', $take);
                        $remaining -= $take;
                    }
                }
                $state['volume_micros'] -= $deal['volume_micros'];
            }
            if ($command) {
                $confirmed = $command->confirmed_volume_micros + $deal['volume_micros'];
                if ($confirmed > $command->requested_volume_micros) {
                    throw new NettingProofViolation('netting_overfill');
                }
                $command->update(['confirmed_volume_micros' => $confirmed, 'status' => $confirmed === $command->requested_volume_micros ? 'filled' : 'unknown',
                    'finished_at' => $confirmed === $command->requested_volume_micros ? now() : null]);
            }
            $seen[$deal['id']] = true;
        }
        if (count($seen) > 10000) {
            throw new NettingProofViolation('netting_history_capacity');
        }
        $remote = array_values(array_filter($link->snapshot->positions, fn (array $position): bool => $position['symbol'] === $ledger->symbol));
        if (count($remote) > 1 || (($remote[0]['volume_micros'] ?? 0) !== $state['volume_micros'])
            || ($state['volume_micros'] > 0 && ($remote[0]['position_ref'] !== $state['position_ref'] || $remote[0]['side'] !== $state['side']))) {
            throw new NettingProofViolation('netting_position_mismatch');
        }
        if ($state['volume_micros'] > 0) {
            $state['ticket'] = $remote[0]['ticket'];
            if (! BigDecimal::of($remote[0]['stop_loss'])->isEqualTo($state['stop_loss'])
                || ! BigDecimal::of($remote[0]['take_profit'])->isEqualTo($state['take_profit'])) {
                throw new NettingProofViolation('netting_protection_mismatch');
            }
        } else {
            $state['position_ref'] = '0';
            $state['ticket'] = '0';
        }
        $state['checked_ms'] = $proof['to_ms'];
        $state['seen_deals'] = array_keys($currentTimes);
        $state['seen_deal_times'] = $currentTimes;
        $state['deal_hashes'] = $currentHashes;
        $ledger->update(['state' => $state]);
        foreach (TerminalNettingAllocation::where('terminal_netting_ledger_id', $ledger->id)->with('copy')->get() as $allocation) {
            $allocation->copy->update(['follower_initial_volume_micros' => $allocation->initial_volume_micros,
                'follower_volume_micros' => $allocation->volume_micros, 'follower_ticket' => $state['ticket'],
                'follower_position_ref' => $state['position_ref'], 'status' => $allocation->volume_micros > 0 ? 'open' : 'closed']);
        }

        return null;
    }

    public function reference(TerminalNettingCommand $command): string
    {
        return 'netting:copy:'.$command->terminal_copy_id.':open';
    }

    private function dealHash(array $deal): string
    {
        $canonical = [];
        foreach (['id', 'position_ref', 'symbol', 'side', 'entry', 'volume_micros', 'magic', 'comment', 'reason', 'time_ms'] as $field) {
            $canonical[$field] = $deal[$field];
        }

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
    }

    public function quarantine(TerminalNettingLedger $ledger, string $reason): string
    {
        $ledger->update(['status' => 'quarantined', 'state' => [...$ledger->state, 'reason' => $reason]]);
        TerminalNettingCommand::where('terminal_netting_ledger_id', $ledger->id)->where('status', 'queued')
            ->update(['status' => 'cancelled', 'error_code' => $reason, 'finished_at' => now()]);

        return $reason;
    }
}
