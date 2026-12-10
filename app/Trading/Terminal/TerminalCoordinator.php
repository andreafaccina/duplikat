<?php

namespace App\Trading\Terminal;

use App\Models\AuditEntry;
use App\Models\CopyRule;
use App\Models\TerminalCommand;
use App\Models\TerminalCopy;
use App\Models\TerminalLink;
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
use App\Trading\VolumeSizer;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Illuminate\Support\Str;

class TerminalCoordinator
{
    public function __construct(private Entitlements $entitlements, private TerminalSymbolMapping $mapping, private OpeningPolicy $openingPolicy,
        private PositionLimit $positionLimit, private TerminalPositionLimit $positionCount, private SymbolExposureLimit $symbolExposureLimit,
        private TerminalSymbolExposure $symbolExposure, private VolumeSizer $volumeSizer, private MasterSources $masterSources) {}

    /** @var list<int> */
    private array $plannedCommands = [];

    /** Caller holds the owner row lock. No broker calls occur inside this transaction. */
    public function reconcile(int $userId): void
    {
        $this->plannedCommands = [];
        $links = TerminalLink::where('user_id', $userId)->with(['account', 'snapshot'])->get()->keyBy('trading_account_id');
        TerminalCommand::where('user_id', $userId)->where('status', 'dispatched')->where('expires_at', '<', now())
            ->update(['status' => 'unknown', 'error_code' => 'receipt_missing']);
        foreach (TerminalCommand::where('user_id', $userId)->whereIn('status', ['dispatched', 'unknown'])->with('copy.rule')->get() as $command) {
            $copy = $command->copy;
            $follower = $links->get($copy->rule->follower_account_id);
            if (! $this->fresh($follower)) {
                continue;
            }
            $remote = $this->remotePosition($copy, $follower->snapshot->positions);
            if (! $remote && $this->hasPotentialPosition($copy, $follower->snapshot->positions)) {
                $command->update(['error_code' => 'ambiguous_position_identity']);

                continue;
            }
            if ($command->kind === 'open' && ! $remote && $command->error_code === 'filled_receipt_waiting_snapshot' && ! empty($command->payload['receipt_ticket'])) {
                $copy->update(['follower_ticket' => $command->payload['receipt_ticket'], 'follower_initial_volume_micros' => $command->payload['receipt_volume_micros'], 'follower_volume_micros' => 0, 'status' => 'closed']);
                $this->filled($command);

                continue;
            }
            if ($command->kind === 'open' && $remote) {
                $volume = (int) $remote['volume_micros'];
                if ($volume === $command->requested_volume_micros || ($command->error_code === 'filled_receipt_waiting_snapshot' && $volume <= $command->requested_volume_micros)) {
                    $initialVolume = $command->error_code === 'filled_receipt_waiting_snapshot' ? ($command->payload['receipt_volume_micros'] ?? $command->requested_volume_micros) : $command->requested_volume_micros;
                    $copy->update(['follower_ticket' => $remote['ticket'], 'follower_position_ref' => $remote['position_ref'], 'follower_initial_volume_micros' => $initialVolume, 'follower_volume_micros' => $volume, 'status' => 'open']);
                    $this->filled($command);
                }
            } elseif ($command->kind === 'close') {
                $volume = (int) ($remote['volume_micros'] ?? 0);
                if ($volume <= $command->before_volume_micros - $command->requested_volume_micros) {
                    $copy->update(['follower_ticket' => $remote['ticket'] ?? $copy->follower_ticket, 'follower_position_ref' => $remote['position_ref'] ?? $copy->follower_position_ref, 'follower_volume_micros' => $volume, 'status' => $volume ? 'open' : 'closed']);
                    $this->filled($command);
                }
            } elseif ($command->kind === 'amend' && $remote && $this->sameProtection($command->payload, $remote)) {
                $this->filled($command);
            }
        }
        $owner = User::findOrFail($userId);
        $paused = $owner->copy_paused || $owner->admin_copy_paused;
        foreach (CopyRule::where('user_id', $userId)->whereIn('follower_account_id', $links->keys())->orderBy('id')->get() as $rule) {
            $masterAccount = TradingAccount::where('user_id', $userId)->find($rule->master_account_id);
            if (! $masterAccount || ! app(TradingEnvironment::class)->accountAllowed($masterAccount, app(TradingEnvironment::class)->forAccount($links[$rule->follower_account_id]->account))) {
                continue;
            }
            $master = $masterAccount ? $this->masterSources->terminal($masterAccount) : null;
            $follower = $links[$rule->follower_account_id];
            if ($master === null || ! $this->fresh($follower) || ! $follower->snapshot->account_state['trade_allowed']) {
                continue;
            }
            $sources = collect($master['positions'])->keyBy('position_ref');
            $retiringSymbols = [];
            foreach (TerminalCopy::where('copy_rule_id', $rule->id)->whereNotNull('follower_ticket')->whereNotIn('status', ['closed', 'externally_closed'])->get() as $copy) {
                $this->manage($rule, $copy, $sources->get($copy->source_position_ref), $follower);
                if ($masterAccount->account_type === 'NETTED' && ! $sources->has($copy->source_position_ref) && $copy->follower_volume_micros > 0
                    && ! in_array($copy->status, ['closed', 'externally_closed'], true)) {
                    $retiringSymbols[] = $copy->symbol;
                }
            }
            foreach ($sources as $ref => $source) {
                if (in_array($source['symbol'], $retiringSymbols, true)) {
                    continue;
                }
                $pair = $this->mapping->forSource($rule, $source['symbol']);
                $copy = TerminalCopy::firstOrCreate(['copy_rule_id' => $rule->id, 'source_position_ref' => (string) $ref], [
                    'user_id' => $userId, 'symbol' => $source['symbol'], 'target_symbol' => $pair['follower'] ?? $source['symbol'],
                    'side' => $source['side'], 'source_initial_volume_micros' => $source['volume_micros'],
                ])->refresh();
                if ($copy->status !== 'observing' || $this->pending($copy)) {
                    continue;
                }
                if (TerminalCommand::where('terminal_copy_id', $copy->id)->where('kind', 'open')->where('status', 'rejected')->exists()) {
                    $copy->update(['status' => 'rejected']);

                    continue;
                }
                $reason = $paused ? ($owner->admin_copy_paused ? 'admin_copy_pause' : 'global_pause') : (! $rule->enabled ? 'rule_disabled' : null);
                if ($masterAccount->status !== 'active' || $follower->account->status !== 'active') {
                    $reason = 'account_paused';
                }
                if (! $pair) {
                    $reason = 'symbol_filtered';
                } elseif ($pair['follower'] !== $this->mapping->target($copy) || $source['symbol'] !== $copy->symbol) {
                    $reason = 'symbol_mapping_changed';
                }
                if ($source['opened_at'] < max($rule->created_at->getTimestampMs(), now()->subSeconds(30)->getTimestampMs()) || $source['opened_at'] > now()->addSeconds(5)->getTimestampMs()) {
                    $reason = 'stale_or_preexisting_position';
                }
                $sourceSpec = collect($master['symbols'])->firstWhere('name', $source['symbol']);
                $targetSpec = collect($follower->snapshot->symbols)->firstWhere('name', $this->mapping->target($copy));
                if ($pair && (! $sourceSpec || ! $targetSpec || ! $this->mapping->compatible($sourceSpec, $targetSpec, $pair['canonical'], $source['symbol'], $this->mapping->target($copy)))) {
                    $reason = 'symbol_specification_mismatch';
                }
                $reason ??= $this->openingPolicy->rejection($rule, $source['side']);
                $reason ??= $rule->hasValidVolumeSizing() ? null : 'invalid_sizing_configuration';
                $reason ??= $this->positionLimit->rejection($follower->account, fn (int $maximum): int => $this->positionCount->occupied($follower, $copy->id, $maximum, $this->plannedCommands));
                if ($reason) {
                    $this->ignore($copy, $reason);

                    continue;
                }
                $sized = app(EconomicRisk::class)->opening($rule, $masterAccount, $follower->account, (int) $source['volume_micros'],
                    1000000, 1000000, (int) $targetSpec['lot_step_micros'],
                    app(EconomicSnapshot::class)->terminalInstrument($targetSpec, $follower->snapshot->observed_at), $source['side'], $source['stop_loss']);
                if ($sized['reason']) {
                    $this->ignore($copy, $sized['reason']);

                    continue;
                }
                $volume = $sized['rounded'];
                if ($volume->isLessThan($targetSpec['min_lot_micros']) || $volume->isGreaterThan($targetSpec['max_lot_micros']) || $volume->isGreaterThan($follower->account->max_order_micros)) {
                    $this->ignore($copy, 'volume_limit');

                    continue;
                }
                $volume = $volume->toInt();
                if (TerminalCommand::where('terminal_link_id', $follower->id)->where('status', 'unknown')->exists()) {
                    continue;
                }
                $reserved = TerminalCommand::where('terminal_link_id', $follower->id)->where('kind', 'open')
                    ->where(fn ($query) => $query->where('status', 'dispatched')->orWhere(fn ($queued) => $queued->where('status', 'queued')->whereIn('id', $this->plannedCommands)))
                    ->sum('requested_volume_micros');
                if (collect($follower->snapshot->positions)->sum('volume_micros') + $reserved + $volume > $follower->account->max_exposure_micros) {
                    $this->ignore($copy, 'max_exposure_exceeded');

                    continue;
                }
                if ($reason = $this->symbolExposureLimit->rejection($follower->account, $volume,
                    fn (int $budget): int => $this->symbolExposure->occupied($follower, $this->mapping->target($copy), $copy->id, $budget, $this->plannedCommands))) {
                    $this->ignore($copy, $reason);

                    continue;
                }
                $copy->update(['source_initial_volume_micros' => $source['volume_micros']]);
                $this->queue($copy, $follower, 'open', $volume, ['symbol' => $this->mapping->target($copy), 'side' => $source['side'], 'ticket' => '0',
                    'stop_loss' => $source['stop_loss'], 'take_profit' => $source['take_profit'], 'magic' => 0,
                    'sizing' => ['fixed_volume_micros' => $rule->fixed_volume_micros, 'multiplier_bps' => $rule->fixed_volume_micros === null ? (int) $rule->multiplier_bps : null,
                        ...($rule->risk_policy === null ? [] : ['risk_policy' => $rule->risk_policy])]]);
            }
        }
        TerminalCommand::where('user_id', $userId)->where('status', 'queued')->whereNotIn('id', $this->plannedCommands)
            ->update(['status' => 'cancelled', 'finished_at' => now()]);
        if ($links->contains(fn (TerminalLink $link): bool => $link->platform === 'mt5' && $link->account->account_type === 'NETTED')) {
            app(NettingCoordinator::class)->reconcile($userId);
        }
    }

    private function manage(CopyRule $rule, TerminalCopy $copy, ?array $source, TerminalLink $follower): void
    {
        if ($source && ($source['symbol'] !== $copy->symbol || $source['side'] !== $copy->side)) {
            $copy->update(['status' => 'needs_review']);

            return;
        }
        $remote = $this->remotePosition($copy, $follower->snapshot->positions);
        if (! $remote && $this->hasPotentialPosition($copy, $follower->snapshot->positions)) {
            $copy->update(['status' => 'needs_review']);

            return;
        }
        $desired = 0;
        if ($remote) {
            $spec = collect($follower->snapshot->symbols)->firstWhere('name', $this->mapping->target($copy));
            if (! $spec) {
                return;
            }
            $desired = $source ? BigInteger::of($copy->follower_initial_volume_micros)->multipliedBy($source['volume_micros'])->quotient($copy->source_initial_volume_micros)->toInt() : 0;
            $step = (int) $spec['lot_step_micros'];
            $minimum = (int) $spec['min_lot_micros'];
            $desired = intdiv($desired, $step) * $step;
            if ($desired > 0 && $desired < $remote['volume_micros'] && $minimum > $remote['volume_micros'] - $desired) {
                $desired = max(0, intdiv($remote['volume_micros'] - $minimum, $step) * $step);
            }
            if ($desired < $minimum) {
                $desired = 0;
            }
            if ($desired < $remote['volume_micros']) {
                TerminalCommand::where('terminal_copy_id', $copy->id)->where('kind', 'amend')->whereIn('status', ['dispatched', 'unknown'])
                    ->update(['status' => 'superseded', 'finished_at' => now(), 'error_code' => 'volume_reduction_has_priority']);
            }
        }
        if (! $source || ! $remote) {
            TerminalCommand::where('terminal_copy_id', $copy->id)->where('kind', 'amend')->whereIn('status', ['dispatched', 'unknown'])
                ->update(['status' => 'superseded', 'finished_at' => now(), 'error_code' => 'position_closed_or_closing']);
        }
        if ($this->pending($copy)) {
            return;
        }
        if (! $remote) {
            $copy->update(['status' => $source ? 'externally_closed' : 'closed', 'follower_volume_micros' => 0]);

            return;
        }
        $copy->update(['follower_ticket' => $remote['ticket'], 'follower_position_ref' => $remote['position_ref'], 'follower_volume_micros' => $remote['volume_micros']]);
        if ($source && $source['volume_micros'] > $copy->source_initial_volume_micros && $copy->status !== 'source_increased') {
            $copy->update(['status' => 'source_increased']);
            AuditEntry::create(['user_id' => $copy->user_id, 'action' => 'terminal.source_increased', 'context' => ['copy_id' => $copy->id, 'reason' => 'increment_not_copied']]);
        }
        $base = ['symbol' => $this->mapping->target($copy), 'side' => $copy->side, 'ticket' => $remote['ticket'], 'magic' => $remote['magic'],
            'stop_loss' => $source['stop_loss'] ?? $remote['stop_loss'], 'take_profit' => $source['take_profit'] ?? $remote['take_profit']];
        if ($desired < $remote['volume_micros']) {
            $this->queue($copy, $follower, 'close', $remote['volume_micros'] - $desired, $base);
        } elseif ($source && ! $this->sameProtection($source, $remote)) {
            $this->queue($copy, $follower, 'amend', 0, $base);
        }
    }

    private function queue(TerminalCopy $copy, TerminalLink $link, string $kind, int $volume, array $payload): void
    {
        $queued = TerminalCommand::where('terminal_copy_id', $copy->id)->where('kind', $kind)->where('status', 'queued')->first();
        $comparison = $queued?->payload;
        if ($kind === 'open' && $comparison) {
            $comparison['magic'] = 0;
        }
        if ($queued && $this->samePayload($comparison, $payload) && $queued->requested_volume_micros === $volume && $queued->before_volume_micros === $copy->follower_volume_micros) {
            $this->plannedCommands[] = $queued->id;

            return;
        }
        $queued?->update(['status' => 'cancelled', 'finished_at' => now()]);
        $prior = TerminalCommand::where('terminal_copy_id', $copy->id)->where('kind', $kind)->where('status', '!=', 'cancelled')->latest('id')->first();
        if ($prior?->status === 'rejected' && $this->samePayload($prior->payload, $payload) && $prior->requested_volume_micros === $volume) {
            return;
        }
        $command = TerminalCommand::create([
            'user_id' => $copy->user_id, 'terminal_link_id' => $link->id, 'terminal_copy_id' => $copy->id,
            'command_id' => (string) Str::uuid(), 'kind' => $kind, 'payload' => $payload, 'status' => 'queued',
            'requested_volume_micros' => $volume, 'before_volume_micros' => $copy->follower_volume_micros, 'queued_at_ms' => now()->getTimestampMs(),
        ]);
        $this->plannedCommands[] = $command->id;
        if ($kind === 'open') {
            abort_if($command->id > 1147483647, 503, 'Spazio identificativi EA esaurito.');
            $magic = 1000000000 + $command->id;
            $command->update(['magic' => $magic, 'payload' => [...$payload, 'magic' => $magic]]);
        }
    }

    private function samePayload(array $left, array $right): bool
    {
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $key => $value) {
            if (! array_key_exists($key, $right)) {
                return false;
            }
            if (is_array($value)) {
                if (! is_array($right[$key]) || ! $this->samePayload($value, $right[$key])) {
                    return false;
                }
            } elseif ($value !== $right[$key]) {
                return false;
            }
        }

        return true;
    }

    private function remotePosition(TerminalCopy $copy, array $positions): ?array
    {
        $open = TerminalCommand::where('terminal_copy_id', $copy->id)->where('kind', 'open')->whereIn('status', ['dispatched', 'unknown', 'filled'])->orderBy('id')->first();
        if (! $open) {
            return null;
        }
        $matches = array_values(array_filter($positions, function (array $p) use ($open, $copy): bool {
            if ($p['magic'] !== $open->magic || $p['symbol'] !== $this->mapping->target($copy) || $p['side'] !== $copy->side) {
                return false;
            }
            if ($copy->follower_position_ref) {
                return $p['position_ref'] === $copy->follower_position_ref;
            }
            $receiptTicket = $open->error_code === 'filled_receipt_waiting_snapshot' ? ($open->payload['receipt_ticket'] ?? null) : null;

            return str_starts_with((string) ($p['comment'] ?? ''), 'DK:'.substr($open->command_id, 0, 24)) || ($receiptTicket && $p['ticket'] === $receiptTicket);
        }));

        return count($matches) === 1 ? $matches[0] : null;
    }

    private function sameProtection(array $source, array $target): bool
    {
        return BigDecimal::of($source['stop_loss'])->isEqualTo($target['stop_loss']) && BigDecimal::of($source['take_profit'])->isEqualTo($target['take_profit']);
    }

    private function hasPotentialPosition(TerminalCopy $copy, array $positions): bool
    {
        $open = TerminalCommand::where('terminal_copy_id', $copy->id)->where('kind', 'open')->whereIn('status', ['dispatched', 'unknown', 'filled'])->orderBy('id')->first();

        return $open && collect($positions)->contains(fn (array $p): bool => $p['magic'] === $open->magic && $p['symbol'] === $this->mapping->target($copy) && $p['side'] === $copy->side);
    }

    private function pending(TerminalCopy $copy): bool
    {
        return TerminalCommand::where('terminal_copy_id', $copy->id)->whereIn('status', ['dispatched', 'unknown'])->exists();
    }

    private function fresh(?TerminalLink $link): bool
    {
        return $link && $link->status === 'online' && app(TradingEnvironment::class)->accountAllowed($link->account)
            && ($link->snapshot?->account_state['demo'] ?? true) === (app(TradingEnvironment::class)->forAccount($link->account) === 'demo')
            && $link->account->account_type !== 'NETTED' && $link->last_seen_at?->gt(now()->subSeconds(15))
            && $link->snapshot && $link->snapshot->continuity_ok && $link->snapshot->observed_at->gt(now()->subSeconds(30)) && $link->snapshot->account_state['connected'];
    }

    private function filled(TerminalCommand $command): void
    {
        $command->update(['status' => 'filled', 'finished_at' => now(), 'confirmed_at_ms' => $command->confirmed_at_ms ?? now()->getTimestampMs(), 'error_code' => null]);
        if ($command->kind === 'open') {
            $this->entitlements->consume($command->user_id, 'terminal:copy:'.$command->terminal_copy_id.':open');
        }
    }

    private function ignore(TerminalCopy $copy, string $reason): void
    {
        $copy->update(['status' => 'ignored']);
        AuditEntry::create(['user_id' => $copy->user_id, 'action' => 'terminal.copy_ignored', 'context' => ['copy_id' => $copy->id, 'reason' => $reason]]);
    }
}
