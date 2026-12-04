<?php

namespace App\Services;

use App\Models\OperationalAlert;
use App\Models\User;
use App\Notifications\OperationalAlertNotification;
use App\Services\Billing\QuotaAlerts;
use App\Services\Billing\RenewalAlerts;
use Illuminate\Support\Facades\DB;

class OperationalAlertDelivery
{
    public function __construct(private QuotaAlerts $quotaAlerts, private RenewalAlerts $renewalAlerts) {}

    public function available(): bool
    {
        return (bool) config('alerts.email_enabled', false)
            && ! in_array(config('mail.default'), ['array', 'log', null, ''], true);
    }

    public function eligible(User $recipient, OperationalAlert $alert): bool
    {
        return $this->available() && $recipient->hasVerifiedEmail() && $recipient->operational_email_enabled
            && $recipient->id === $alert->user_id && $alert->status === 'active' && $alert->activated_at !== null
            && ($alert->severity === 'critical' || ($alert->severity === 'warning' && $recipient->operational_email_min_severity === 'warning'))
            && ($alert->source !== 'billing' || match ($alert->code) {
                'billing_quota_near_limit', 'billing_quota_exhausted' => $this->quotaAlerts->matches($alert),
                'billing_renewal_uncertain', 'billing_renewal_authorization_required', 'billing_renewal_attention' => $this->renewalAlerts->matches($alert),
                default => false,
            });
    }

    public function enqueue(OperationalAlert $alert): void
    {
        DB::transaction(function () use ($alert): void {
            $current = OperationalAlert::whereKey($alert->id)->lockForUpdate()->firstOrFail();
            if ($current->generation !== $alert->generation || $current->email_queued_at !== null) {
                return;
            }
            $recipient = User::findOrFail($current->user_id);
            if (! $this->eligible($recipient, $current)) {
                return;
            }
            $recipient->notify(new OperationalAlertNotification($current->id, $current->generation));
            $current->forceFill(['email_queued_at' => now()])->save();
        }, 3);
    }
}
