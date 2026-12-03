<?php

namespace App\Services\Billing;

use App\Models\BillingPlan;
use App\Models\BillingSubscription;
use App\Models\BillingUsage;
use App\Models\BillingUsagePeriod;
use App\Models\CopyRule;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class Entitlements
{
    /** @return array{plan: array<string, mixed>, max_copy_pairs: int, monthly_trade_limit: ?int} */
    public function limits(int $userId): array
    {
        $subscription = $this->effectiveSubscription($userId);
        $snapshot = $subscription?->plan_snapshot;
        if (! is_array($snapshot) || ! isset($snapshot['max_copy_pairs']) || ! array_key_exists('monthly_trade_limit', $snapshot)) {
            $snapshot = BillingPlan::where('code', 'free')->firstOrFail()->snapshot();
        }

        return [
            'plan' => $snapshot,
            'max_copy_pairs' => (int) $snapshot['max_copy_pairs'],
            'monthly_trade_limit' => $snapshot['monthly_trade_limit'] === null ? null : (int) $snapshot['monthly_trade_limit'],
        ];
    }

    public function canEnableRule(int $userId, ?int $excludedRuleId = null): bool
    {
        $rules = CopyRule::where('user_id', $userId)->where('enabled', true);
        if ($excludedRuleId !== null) {
            $rules->where('id', '!=', $excludedRuleId);
        }

        return $rules->count() < $this->limits($userId)['max_copy_pairs'];
    }

    public function ruleAllowed(int $userId, int $ruleId): bool
    {
        return CopyRule::where('user_id', $userId)->where('enabled', true)->orderBy('id')
            ->limit($this->limits($userId)['max_copy_pairs'])->pluck('id')->contains($ruleId);
    }

    /** The caller holds the owner's row lock; null authorizes this stable opening reference. */
    public function reserve(int $userId, int $ruleId, string $reference): ?string
    {
        $this->requireTransaction();
        if ($reference === '' || strlen($reference) > 100) {
            throw new InvalidArgumentException('Billing reference must contain between 1 and 100 bytes.');
        }
        $usage = BillingUsage::where('user_id', $userId)->where('reference', $reference)->first();
        if ($usage && in_array($usage->status, ['reserved', 'consumed'], true)) {
            return null;
        }
        if (! $this->ruleAllowed($userId, $ruleId)) {
            return 'billing_pair_limit';
        }
        $period = BillingUsagePeriod::firstOrCreate(['user_id' => $userId, 'period_start' => $this->periodStart()]);
        $limit = $this->limits($userId)['monthly_trade_limit'];
        if ($limit !== null && $period->reserved_count + $period->consumed_count >= $limit) {
            return 'billing_trade_limit';
        }
        if ($usage) {
            $usage->update(['period_start' => $period->period_start, 'status' => 'reserved']);
        } else {
            BillingUsage::create(['user_id' => $userId, 'reference' => $reference, 'period_start' => $period->period_start, 'status' => 'reserved']);
        }
        $period->increment('reserved_count');

        return null;
    }

    /** The original reservation month is authoritative, including late broker confirmations. */
    public function consume(int $userId, string $reference): void
    {
        $this->requireTransaction();
        $usage = BillingUsage::where('user_id', $userId)->where('reference', $reference)->first();
        if (! $usage || $usage->status !== 'reserved') {
            return;
        }
        $period = BillingUsagePeriod::where('user_id', $userId)->where('period_start', $usage->period_start->toDateString())->firstOrFail();
        if ($period->reserved_count < 1) {
            throw new LogicException('Billing reservation counter is inconsistent.');
        }
        $period->update(['reserved_count' => $period->reserved_count - 1, 'consumed_count' => $period->consumed_count + 1]);
        $usage->update(['status' => 'consumed']);
    }

    /** A known refusal releases a reservation; a confirmed opening is never refunded. */
    public function release(int $userId, string $reference): void
    {
        $this->requireTransaction();
        $usage = BillingUsage::where('user_id', $userId)->where('reference', $reference)->first();
        if (! $usage || $usage->status !== 'reserved') {
            return;
        }
        $period = BillingUsagePeriod::where('user_id', $userId)->where('period_start', $usage->period_start->toDateString())->firstOrFail();
        if ($period->reserved_count < 1) {
            throw new LogicException('Billing reservation counter is inconsistent.');
        }
        $period->decrement('reserved_count');
        $usage->update(['status' => 'released']);
    }

    /** @return array<string, mixed> */
    public function summary(int $userId): array
    {
        $limits = $this->limits($userId);
        $periodStart = $this->periodStart();
        $period = BillingUsagePeriod::where('user_id', $userId)->where('period_start', $periodStart)->first();
        $used = $period?->consumed_count ?? 0;
        $reserved = $period?->reserved_count ?? 0;
        $effective = $this->effectiveSubscription($userId);
        $latest = $effective ?? BillingSubscription::where('user_id', $userId)->latest('id')->first();
        $allowedRuleIds = CopyRule::where('user_id', $userId)->where('enabled', true)->orderBy('id')->limit($limits['max_copy_pairs'])->pluck('id')->all();

        return [
            ...$limits,
            'period_start' => $periodStart,
            'period_end' => now('UTC')->startOfMonth()->addMonth()->toDateString(),
            'timezone' => 'UTC',
            'used' => $used,
            'reserved' => $reserved,
            'remaining' => $limits['monthly_trade_limit'] === null ? null : max(0, $limits['monthly_trade_limit'] - $used - $reserved),
            'enabled_pairs' => CopyRule::where('user_id', $userId)->where('enabled', true)->count(),
            'active_copy_pairs' => count($allowedRuleIds),
            'allowed_rule_ids' => $allowedRuleIds,
            'payment_status' => $latest?->status ?? 'free',
            'subscription_status' => $latest?->status ?? 'free',
            'paid_until' => $effective?->paid_until?->toIso8601String(),
            'cancel_at_period_end' => $effective?->cancel_at_period_end ?? false,
        ];
    }

    private function effectiveSubscription(int $userId): ?BillingSubscription
    {
        return BillingSubscription::where('user_id', $userId)->where('status', 'active')->where('paid_until', '>', now('UTC'))->latest('id')->first();
    }

    private function periodStart(): string
    {
        return now('UTC')->startOfMonth()->toDateString();
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Billing usage changes require a transaction holding the owner row lock.');
        }
    }
}
