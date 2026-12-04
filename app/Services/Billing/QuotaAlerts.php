<?php

namespace App\Services\Billing;

use App\Models\BillingUsagePeriod;
use App\Models\OperationalAlert;
use Carbon\CarbonImmutable;

class QuotaAlerts
{
    private const int WarningPercent = 80;

    public function __construct(private Entitlements $entitlements) {}

    /**
     * @return array{
     *     quota: array{period_start: string, period_end: string, timezone: string, monthly_trade_limit: ?int,
     *         used: int, reserved: int, remaining: ?int, warning_percent: int, warning_at: ?int, state: string},
     *     issue: array{key: string, code: string, source: string, entity_id: null, severity: string, count: int}|null
     * }
     */
    public function forUser(int $userId, ?CarbonImmutable $now = null): array
    {
        $month = ($now ?? CarbonImmutable::now('UTC'))->setTimezone('UTC')->startOfMonth();
        $periodStart = $month->toDateString();
        $limit = $this->entitlements->limits($userId)['monthly_trade_limit'];
        $period = BillingUsagePeriod::where('user_id', $userId)->where('period_start', $periodStart)->first(['consumed_count', 'reserved_count']);
        $used = $period?->consumed_count ?? 0;
        $reserved = $period?->reserved_count ?? 0;
        $total = $used + $reserved;
        $warningAt = $limit === null ? null : intdiv($limit * self::WarningPercent + 99, 100);
        $state = match (true) {
            $limit === null => 'unlimited',
            $total >= $limit => 'exhausted',
            $total >= $warningAt => 'near_limit',
            default => 'available',
        };
        $code = match ($state) {
            'near_limit' => 'billing_quota_near_limit',
            'exhausted' => 'billing_quota_exhausted',
            default => null,
        };

        return [
            'quota' => [
                'period_start' => $periodStart,
                'period_end' => $month->addMonth()->toDateString(),
                'timezone' => 'UTC',
                'monthly_trade_limit' => $limit,
                'used' => $used,
                'reserved' => $reserved,
                'remaining' => $limit === null ? null : max(0, $limit - $total),
                'warning_percent' => self::WarningPercent,
                'warning_at' => $warningAt,
                'state' => $state,
            ],
            'issue' => $code === null ? null : [
                'key' => 'billing:'.$periodStart.':'.$code,
                'code' => $code,
                'source' => 'billing',
                'entity_id' => null,
                'severity' => $state === 'exhausted' ? 'critical' : 'warning',
                'count' => 1,
            ],
        ];
    }

    public function matches(OperationalAlert $alert): bool
    {
        if ($alert->source !== 'billing') {
            return false;
        }
        $issue = $this->forUser($alert->user_id)['issue'];

        return $issue !== null && $issue['key'] === $alert->fingerprint
            && $issue['code'] === $alert->code && $issue['severity'] === $alert->severity;
    }
}
