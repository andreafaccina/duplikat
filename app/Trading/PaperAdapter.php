<?php

namespace App\Trading;

use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\PaperPosition;
use App\Models\TradeEvent;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\Billing\Entitlements;

class PaperAdapter implements ExecutionAdapter
{
    public function __construct(private Entitlements $entitlements, private OpeningPolicy $openingPolicy, private PositionLimit $positionLimit,
        private SymbolExposureLimit $symbolExposureLimit, private VolumeSizer $volumeSizer) {}

    public function execute(CopyExecution $execution, TradeEvent $event, CopyRule $rule, TradingAccount $follower, User $owner): bool
    {
        $positionQuery = PaperPosition::where('copy_rule_id', $rule->id)->where('position_ref', $event->position_ref);
        if ($event->kind === 'close') {
            $open = TradeEvent::where('master_account_id', $event->master_account_id)->where('position_ref', $event->position_ref)->where('kind', 'open')->firstOrFail();
            if (CopyExecution::where('trade_event_id', $open->id)->where('copy_rule_id', $rule->id)->where('status', 'pending')->exists()) {
                return false;
            }
            $position = $positionQuery->where('status', 'open')->first();
            if (! $position) {
                return $this->reject($execution, 'no_open_position');
            }
            $position->update(['status' => 'closed']);
            $this->complete($execution, $position->volume_micros);

            return true;
        }
        $master = TradingAccount::findOrFail($event->master_account_id);
        if ($execution->dispatch_generation > 1 && TradeEvent::where('master_account_id', $event->master_account_id)
            ->where('position_ref', $event->position_ref)->where('kind', 'close')->exists()) {
            return $this->reject($execution, 'recovery_source_closed');
        }
        if ($owner->admin_copy_paused) {
            return $this->reject($execution, 'admin_copy_pause');
        }
        if ($owner->copy_paused) {
            return $this->reject($execution, 'global_pause');
        }
        if (! $rule->enabled) {
            return $this->reject($execution, 'rule_disabled');
        }
        if ($follower->mode !== 'paper' || $master->mode !== 'paper') {
            return $this->reject($execution, 'live_not_supported');
        }
        if ($follower->status !== 'active' || $master->status !== 'active') {
            return $this->reject($execution, 'account_paused');
        }
        if (! in_array($event->symbol, $rule->symbols, true)) {
            return $this->reject($execution, 'symbol_filtered');
        }
        if ($reason = $this->openingPolicy->rejection($rule, $event->side)) {
            return $this->reject($execution, $reason);
        }
        if (! $rule->hasValidVolumeSizing()) {
            return $this->reject($execution, 'invalid_sizing_configuration');
        }
        if ($positionQuery->exists()) {
            return $this->reject($execution, 'position_exists');
        }
        if ($reason = $this->positionLimit->rejection($follower, fn (int $maximum): int => PaperPosition::where('follower_account_id', $follower->id)
            ->where('status', 'open')->limit($maximum)->get(['id'])->count())) {
            return $this->reject($execution, $reason);
        }
        $sized = app(EconomicRisk::class)->opening($rule, $master, $follower, (int) $event->volume_micros,
            1000000, 1000000, (int) $follower->lot_step_micros);
        if ($sized['reason']) {
            return $this->reject($execution, $sized['reason']);
        }
        $volume = $sized['rounded'];
        if ($volume->isLessThan($follower->min_lot_micros)) {
            return $this->reject($execution, 'below_minimum_volume');
        }
        if ($volume->isGreaterThan($follower->max_order_micros)) {
            return $this->reject($execution, 'max_order_exceeded');
        }
        $volume = $volume->toInt();
        $exposure = PaperPosition::where('follower_account_id', $follower->id)->where('status', 'open')->sum('volume_micros');
        if ($exposure + $volume > $follower->max_exposure_micros) {
            return $this->reject($execution, 'max_exposure_exceeded');
        }
        if ($reason = $this->symbolExposureLimit->rejection($follower, $volume, function (int $budget) use ($follower, $event): int {
            $exposure = 0;
            $positions = PaperPosition::where('user_id', $follower->user_id)->where('follower_account_id', $follower->id)->where('status', 'open')
                ->where('symbol', $event->symbol)->cursor(['symbol', 'volume_micros']);
            foreach ($positions as $position) {
                if ($position->symbol === $event->symbol) {
                    $exposure += $position->volume_micros;
                    if ($exposure > $budget) {
                        break;
                    }
                }
            }

            return $exposure;
        })) {
            return $this->reject($execution, $reason);
        }
        $reference = 'paper:execution:'.$execution->id;
        if ($reason = $this->entitlements->reserve($owner->id, $rule->id, $reference)) {
            return $this->reject($execution, $reason);
        }
        PaperPosition::create([
            'user_id' => $owner->id, 'copy_rule_id' => $rule->id, 'follower_account_id' => $follower->id,
            'position_ref' => $event->position_ref, 'symbol' => $event->symbol, 'side' => $event->side, 'volume_micros' => $volume,
        ]);
        $this->complete($execution, $volume);
        $this->entitlements->consume($owner->id, $reference);

        return true;
    }

    private function reject(CopyExecution $execution, string $reason): bool
    {
        $execution->update(['status' => 'rejected', 'reason' => $reason, 'processed_at' => now()]);

        return true;
    }

    private function complete(CopyExecution $execution, int $volume): void
    {
        $execution->update(['status' => 'simulated', 'volume_micros' => $volume, 'processed_at' => now()]);
    }
}
