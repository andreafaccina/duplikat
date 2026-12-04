<?php

namespace App\Services\Billing;

use App\Models\BillingSubscription;
use App\Models\OperationalAlert;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class RenewalAlerts
{
    public const array Codes = ['billing_renewal_uncertain', 'billing_renewal_authorization_required', 'billing_renewal_attention'];

    /**
     * @return array{
     *     renewal: array{state: string, provider: ?string, paid_until: ?string},
     *     issue: array{key: string, code: string, source: string, entity_id: null, severity: string, count: int}|null
     * }
     */
    public function forUser(int $userId, ?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now('UTC'))->setTimezone('UTC');
        $uncertain = DB::table('billing_renewals as renewal')
            ->join('billing_subscriptions as subscription', 'subscription.id', '=', 'renewal.billing_subscription_id')
            ->join('billing_mandates as mandate', 'mandate.id', '=', 'renewal.billing_mandate_id')
            ->where('renewal.user_id', $userId)->where('subscription.user_id', $userId)->where('mandate.user_id', $userId)
            ->whereColumn('mandate.billing_subscription_id', 'subscription.id')
            ->where('subscription.provider', 'bancasella')->whereNotNull('subscription.paid_until')
            ->where('renewal.due_at', '<=', $now)
            ->where(function (Builder $query) use ($now): void {
                $query->where('renewal.status', 'unknown')->orWhere(function (Builder $submitting) use ($now): void {
                    $submitting->where('renewal.status', 'submitting')->where('renewal.created_at', '<', $now->subSeconds(60));
                });
            })->orderByDesc('renewal.id')->first(['renewal.id', 'subscription.paid_until']);
        if ($uncertain !== null) {
            return $this->result('uncertain', 'bancasella', CarbonImmutable::parse($uncertain->paid_until, 'UTC'),
                'billing:renewal:'.$uncertain->id.':billing_renewal_uncertain', 'billing_renewal_uncertain');
        }

        $subscription = BillingSubscription::where('user_id', $userId)->latest('id')
            ->first(['id', 'provider', 'status', 'provider_status', 'paid_until', 'cancel_at_period_end']);
        if ($subscription === null || ! in_array($subscription->provider, ['stripe', 'paypal', 'bancasella'], true) || $subscription->paid_until === null) {
            return $this->result('none', null, null);
        }
        if ($subscription->provider === 'bancasella' && $subscription->provider_status === 'EXPIRED') {
            return $this->subscriptionIssue($subscription, 'authorization_required', 'billing_renewal_authorization_required');
        }
        if (in_array($subscription->status, ['past_due', 'unpaid', 'paused'], true) && ! $subscription->cancel_at_period_end
            && ! in_array(strtoupper((string) $subscription->provider_status), ['CANCELLED', 'CANCELED'], true)) {
            return $this->subscriptionIssue($subscription, 'attention', 'billing_renewal_attention');
        }
        if (in_array($subscription->status, ['canceled', 'incomplete', 'incomplete_expired'], true)) {
            return $this->result('none', null, null);
        }

        return $this->result('ok', $subscription->provider, $subscription->paid_until);
    }

    public function matches(OperationalAlert $alert): bool
    {
        if ($alert->source !== 'billing' || ! in_array($alert->code, self::Codes, true)) {
            return false;
        }
        $issue = $this->forUser($alert->user_id)['issue'];

        return $issue !== null && $issue['key'] === $alert->fingerprint
            && $issue['code'] === $alert->code && $issue['severity'] === $alert->severity;
    }

    /** @return array{renewal: array{state: string, provider: ?string, paid_until: ?string}, issue: array<string, int|string|null>|null} */
    private function subscriptionIssue(BillingSubscription $subscription, string $state, string $code): array
    {
        return $this->result($state, $subscription->provider, $subscription->paid_until,
            'billing:subscription:'.$subscription->id.':'.$subscription->paid_until->getTimestamp().':'.$code, $code);
    }

    /** @return array{renewal: array{state: string, provider: ?string, paid_until: ?string}, issue: array<string, int|string|null>|null} */
    private function result(string $state, ?string $provider, ?CarbonImmutable $paidUntil, ?string $key = null, ?string $code = null): array
    {
        return [
            'renewal' => ['state' => $state, 'provider' => $provider, 'paid_until' => $paidUntil?->setTimezone('UTC')->toIso8601String()],
            'issue' => $key === null ? null : ['key' => $key, 'code' => $code, 'source' => 'billing',
                'entity_id' => null, 'severity' => 'critical', 'count' => 1],
        ];
    }
}
