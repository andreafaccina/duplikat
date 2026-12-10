<?php

namespace App\Trading\Terminal;

use App\Models\AuditEntry;
use App\Models\TerminalCommand;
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

class TerminalDelivery
{
    public function __construct(private Entitlements $entitlements, private TerminalSymbolMapping $mapping, private OpeningPolicy $openingPolicy,
        private PositionLimit $positionLimit, private TerminalPositionLimit $positionCount, private SymbolExposureLimit $symbolExposureLimit,
        private TerminalSymbolExposure $symbolExposure, private VolumeSizer $volumeSizer, private MasterSources $masterSources) {}

    /** Caller holds the owner and link row locks; dispatch is committed before the command leaves Laravel. */
    public function claim(TerminalLink $link): ?string
    {
        $link->unsetRelation('account')->unsetRelation('snapshot');
        $link->loadMissing(['snapshot', 'account']);
        if ($link->account->account_type === 'NETTED') {
            return app(NettingDelivery::class)->claim($link);
        }
        if ($link->status !== 'online' || ! $link->lease_expires_at?->isFuture() || ! $link->last_seen_at?->gt(now()->subSeconds(15))
            || ! app(TradingEnvironment::class)->accountAllowed($link->account)
            || ($link->snapshot?->account_state['demo'] ?? true) !== (app(TradingEnvironment::class)->forAccount($link->account) === 'demo')
            || $link->account->account_type === 'NETTED' || ! $link->snapshot?->continuity_ok
            || ! $link->snapshot->observed_at->gt(now()->subSeconds(30)) || ! $link->snapshot->account_state['connected'] || ! $link->snapshot->account_state['trade_allowed']) {
            return null;
        }
        if (TerminalCommand::where('terminal_link_id', $link->id)->whereIn('status', ['dispatched', 'unknown'])->exists()) {
            return null;
        }
        $command = TerminalCommand::where('terminal_link_id', $link->id)->where('status', 'queued')
            ->orderByRaw("CASE kind WHEN 'close' THEN 0 WHEN 'amend' THEN 1 ELSE 2 END")->orderBy('id')->first();
        if (! $command) {
            return null;
        }
        if ($command->kind === 'open') {
            $owner = User::findOrFail($link->user_id);
            $reason = $owner->admin_copy_paused ? 'admin_copy_pause' : ($owner->copy_paused ? 'global_pause' : null);
            $reason ??= $this->openingPolicy->rejection($command->copy->rule, $command->copy->side);
            $reason ??= $command->copy->rule->hasValidVolumeSizing() ? null : 'invalid_sizing_configuration';
            $reason ??= $this->positionLimit->rejection($link->account, fn (int $maximum): int => $this->positionCount->occupied($link, $command->terminal_copy_id, $maximum));
            if ($reason) {
                $command->update(['status' => 'cancelled', 'finished_at' => now(), 'error_code' => $reason]);
                $command->copy->update(['status' => 'ignored']);
                AuditEntry::create(['user_id' => $link->user_id, 'action' => 'terminal.copy_ignored',
                    'context' => ['copy_id' => $command->terminal_copy_id, 'reason' => $reason]]);

                return null;
            }
        }
        if ($command->kind === 'open' && ($reason = $this->mappingRejection($command, $link))) {
            $command->update(['status' => 'cancelled', 'finished_at' => now(), 'error_code' => $reason]);
            $command->copy->update(['status' => $command->copy->follower_ticket ? 'needs_review' : 'ignored']);
            AuditEntry::create(['user_id' => $link->user_id, 'action' => 'terminal.copy_ignored', 'context' => ['copy_id' => $command->terminal_copy_id, 'reason' => $reason]]);

            return null;
        }
        if ($command->kind === 'open' && ($reason = $this->entitlements->reserve($link->user_id, $command->copy->copy_rule_id, 'terminal:copy:'.$command->terminal_copy_id.':open'))) {
            $command->update(['status' => 'cancelled', 'finished_at' => now(), 'error_code' => $reason]);
            $command->copy->update(['status' => 'ignored']);
            AuditEntry::create(['user_id' => $link->user_id, 'action' => 'terminal.copy_ignored', 'context' => ['copy_id' => $command->terminal_copy_id, 'reason' => $reason]]);

            return null;
        }
        $issued = now()->getTimestampMs();
        $expires = now()->addSeconds(10);
        $command->update(['status' => 'dispatched', 'submitted_at' => now(), 'dispatched_at_ms' => $issued, 'expires_at' => $expires]);
        $payload = $command->payload;

        return implode('|', ['COMMAND', $command->command_id, $command->kind, $payload['symbol'], $payload['side'], $command->requested_volume_micros,
            $payload['ticket'] ?? '0', $payload['stop_loss'], $payload['take_profit'], $payload['magic'], $issued, $expires->getTimestampMs()]);
    }

    private function mappingRejection(TerminalCommand $command, TerminalLink $follower): ?string
    {
        $copy = $command->copy;
        $rule = $copy->rule;
        $pair = $this->mapping->forSource($rule, $copy->symbol);
        $target = $this->mapping->target($copy);
        if (! $pair || $pair['follower'] !== $target || ($command->payload['symbol'] ?? null) !== $target) {
            return 'symbol_mapping_changed';
        }
        $masterAccount = TradingAccount::where('user_id', $follower->user_id)->find($rule->master_account_id);
        if (! $masterAccount || ! app(TradingEnvironment::class)->accountAllowed($masterAccount, app(TradingEnvironment::class)->forAccount($follower->account))) {
            return 'trading_environment_mismatch';
        }
        $master = $masterAccount ? $this->masterSources->terminal($masterAccount) : null;
        if ($master === null) {
            return 'source_snapshot_unavailable';
        }
        $current = collect($master['positions'])->first(fn (array $position): bool => (string) $position['position_ref'] === (string) $copy->source_position_ref);
        if ($current === null) {
            return 'source_position_closed';
        }
        if ($current['symbol'] !== $copy->symbol || $current['side'] !== $copy->side || (int) $current['volume_micros'] !== (int) $copy->source_initial_volume_micros) {
            return 'source_position_changed';
        }
        $sourceSpec = collect($master['symbols'])->firstWhere('name', $copy->symbol);
        $targetSpec = collect($follower->snapshot->symbols)->firstWhere('name', $target);
        if (! $sourceSpec || ! $targetSpec || ! $this->mapping->compatible($sourceSpec, $targetSpec, $pair['canonical'], $copy->symbol, $target)) {
            return 'symbol_specification_mismatch';
        }
        if ($copy->source_initial_volume_micros < 1) {
            return 'configuration_changed';
        }
        if (array_key_exists('sizing', $command->payload)) {
            $sizing = $command->payload['sizing'];
            if (! is_array($sizing) || count($sizing) !== ($rule->risk_policy === null ? 2 : 3) || ! array_key_exists('fixed_volume_micros', $sizing) || ! array_key_exists('multiplier_bps', $sizing)
                || $sizing['fixed_volume_micros'] !== $rule->fixed_volume_micros
                || ($sizing['risk_policy'] ?? null) != $rule->risk_policy
                || $sizing['multiplier_bps'] !== ($rule->fixed_volume_micros === null ? (int) $rule->multiplier_bps : null)) {
                return 'configuration_changed';
            }
        }
        $sized = app(EconomicRisk::class)->opening($rule, $masterAccount, $follower->account, (int) $copy->source_initial_volume_micros,
            1000000, 1000000, (int) $targetSpec['lot_step_micros'],
            app(EconomicSnapshot::class)->terminalInstrument($targetSpec, $follower->snapshot->observed_at), $copy->side, $command->payload['stop_loss']);
        if ($sized['reason']) {
            return $sized['reason'];
        }
        if (! $sized['rounded']->isEqualTo($command->requested_volume_micros)) {
            return 'configuration_changed';
        }
        $volume = $sized['rounded']->toInt();
        if ($volume < $targetSpec['min_lot_micros'] || $volume > $targetSpec['max_lot_micros'] || $volume > $follower->account->max_order_micros) {
            return 'volume_limit';
        }
        if (collect($follower->snapshot->positions)->sum('volume_micros') + $volume > $follower->account->max_exposure_micros) {
            return 'max_exposure_exceeded';
        }

        return $this->symbolExposureLimit->rejection($follower->account, $volume,
            fn (int $budget): int => $this->symbolExposure->occupied($follower, $target, $copy->id, $budget));
    }

    /** @return array<string, string> */
    public function headers(TerminalLink $link): array
    {
        $pending = TerminalCommand::where('user_id', $link->user_id)->where('status', 'queued')->distinct()->pluck('terminal_link_id');
        $pending = $pending->concat(app(NettingDelivery::class)->pendingLinks($link->user_id))->unique();

        return [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Duplikat-Scope' => hash_hmac('sha256', 'terminal-owner:'.$link->user_id, (string) config('app.key')),
            'X-Duplikat-Link' => (string) $link->id,
            'X-Duplikat-Pending' => $pending->implode(','),
        ];
    }
}
