<?php

namespace App\Services\Billing;

use App\Models\AuditEntry;
use App\Models\BillingCheckout;
use App\Models\BillingPlan;
use App\Models\BillingSubscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PayPalPayments
{
    public function __construct(private PayPalClient $paypal, private CheckoutGuard $guard) {}

    public function checkout(int $userId, int $planId, string $requestKey): string
    {
        abort_unless($this->paypal->configured(), 503, 'PayPal non configurato sul server.');
        $checkout = DB::transaction(function () use ($userId, $planId, $requestKey): BillingCheckout {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $existing = BillingCheckout::where('user_id', $userId)->where('request_key', $requestKey)->first();
            if ($existing) {
                abort_unless($existing->provider === 'paypal' && $existing->billing_plan_id === $planId, 409, 'Richiesta di pagamento già utilizzata per un piano o provider diverso.');
                abort_unless(in_array($existing->status, ['creating', 'open'], true), 409, 'Pagamento già concluso o da verificare.');

                return $existing;
            }
            $this->guard->assertCanCreate($userId);
            $plan = BillingPlan::whereKey($planId)->where('active', true)->where('code', '!=', 'free')->firstOrFail();
            abort_unless($plan->monthly_price_cents > 0 && $plan->paypal_plan_id, 422, 'Piano PayPal non configurato.');

            return BillingCheckout::create([
                'user_id' => $userId, 'billing_plan_id' => $plan->id, 'provider' => 'paypal', 'request_key' => $requestKey,
                'checkout_key' => (string) Str::uuid(), 'plan_snapshot' => $plan->only(['name', 'code', 'currency', 'monthly_price_cents', 'max_copy_pairs', 'monthly_trade_limit', 'paypal_plan_id']),
                'status' => 'creating', 'expires_at' => now()->addHour(),
            ]);
        }, 3);
        if ($checkout->provider_subscription_id) {
            $remote = $this->paypal->request('GET', '/v1/billing/subscriptions/'.$this->paypal->identifier($checkout->provider_subscription_id));
            $this->assertCheckout($checkout, $remote);
            abort_unless(($remote['status'] ?? null) === 'APPROVAL_PENDING', 409, 'Il pagamento PayPal attende la sincronizzazione o è già concluso.');

            return $this->approvalLink($remote);
        }
        abort_unless($checkout->expires_at?->isFuture(), 409, 'Preparazione del pagamento da verificare. Nessun altro abbonamento verrà avviato.');
        $snapshot = $checkout->plan_snapshot;
        $providerPlanId = $this->paypal->identifier($snapshot['paypal_plan_id'] ?? null, 'P');
        $this->paypal->assertPlan($this->paypal->request('GET', '/v1/billing/plans/'.$providerPlanId), $snapshot);
        $remote = $this->paypal->request('POST', '/v1/billing/subscriptions', [
            'plan_id' => $providerPlanId, 'custom_id' => $checkout->checkout_key,
            'application_context' => ['brand_name' => 'Duplikat', 'shipping_preference' => 'NO_SHIPPING', 'user_action' => 'SUBSCRIBE_NOW',
                'return_url' => $this->returnUrl('success'), 'cancel_url' => $this->returnUrl('cancelled')],
        ], $checkout->checkout_key);
        $subscriptionId = $this->paypal->identifier($remote['id'] ?? null);
        $this->assertCheckout($checkout, $remote);
        abort_unless(($remote['status'] ?? null) === 'APPROVAL_PENDING', 502, 'Stato iniziale PayPal non valido.');
        $url = $this->approvalLink($remote);
        DB::transaction(function () use ($userId, $checkout, $subscriptionId, $url): void {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $locked = BillingCheckout::where('user_id', $userId)->findOrFail($checkout->id);
            abort_if($locked->provider_subscription_id && $locked->provider_subscription_id !== $subscriptionId, 409, 'Pagamento modificato durante la preparazione.');
            $locked->update(['provider_session_id' => $subscriptionId, 'provider_subscription_id' => $subscriptionId, 'url' => $url,
                'status' => $locked->status === 'completed' ? 'completed' : 'open', 'error_code' => null]);
            AuditEntry::create(['user_id' => $userId, 'action' => 'billing.checkout_prepared', 'context' => ['checkout_id' => $locked->id, 'provider' => 'paypal']]);
        }, 3);

        return $url;
    }

    public function portal(int $userId): string
    {
        abort(422, 'Per annullare il rinnovo PayPal usa il comando di disdetta nell’area Abbonamento. Il metodo di pagamento si gestisce dal proprio account PayPal.');
    }

    public function cancel(int $userId): void
    {
        $subscription = BillingSubscription::where('user_id', $userId)->where('provider', 'paypal')->whereNotIn('status', ['canceled', 'incomplete_expired'])->latest('id')->firstOrFail();
        $id = $this->paypal->identifier($subscription->provider_subscription_id);
        $remote = $this->paypal->request('GET', '/v1/billing/subscriptions/'.$id);
        $this->assertSubscription($subscription, $remote);
        if (($remote['status'] ?? null) !== 'CANCELLED') {
            $this->paypal->request('POST', '/v1/billing/subscriptions/'.$id.'/cancel', ['reason' => 'Disdetta richiesta dal cliente Duplikat.']);
            $remote = $this->paypal->request('GET', '/v1/billing/subscriptions/'.$id);
        }
        $this->assertSubscription($subscription, $remote);
        abort_unless(($remote['status'] ?? null) === 'CANCELLED', 503, 'Conferma della disdetta PayPal in attesa.');
        DB::transaction(function () use ($userId, $subscription): void {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $locked = BillingSubscription::where('user_id', $userId)->findOrFail($subscription->id);
            $locked->update(['provider_status' => 'CANCELLED', 'status' => $locked->paid_until === null ? 'incomplete' : ($locked->paid_until->isFuture() ? 'active' : 'canceled'), 'cancel_at_period_end' => true,
                'sync_version' => $locked->sync_version + 1]);
            AuditEntry::create(['user_id' => $userId, 'action' => 'billing.subscription_cancelled', 'context' => ['subscription_id' => $locked->id, 'provider' => 'paypal']]);
        }, 3);
    }

    /** @param array<string, mixed> $remote */
    private function assertSubscription(BillingSubscription $subscription, array $remote): void
    {
        abort_unless(($remote['id'] ?? null) === $subscription->provider_subscription_id && ($remote['plan_id'] ?? null) === $subscription->plan_snapshot['paypal_plan_id']
            && ($remote['custom_id'] ?? null) === ($subscription->plan_snapshot['checkout_key'] ?? null)
            && ($subscription->provider_customer_id === null || ($remote['subscriber']['payer_id'] ?? null) === $subscription->provider_customer_id), 502, 'Abbonamento PayPal non corrispondente.');
    }

    /** @param array<string, mixed> $remote */
    private function assertCheckout(BillingCheckout $checkout, array $remote): void
    {
        abort_unless(($remote['plan_id'] ?? null) === $checkout->plan_snapshot['paypal_plan_id'] && ($remote['custom_id'] ?? null) === $checkout->checkout_key
            && ! ($remote['plan_overridden'] ?? false) && (! isset($remote['quantity']) || (string) $remote['quantity'] === '1'), 502, 'Pagamento PayPal non corrispondente.');
    }

    /** @param array<string, mixed> $remote */
    private function approvalLink(array $remote): string
    {
        foreach ($remote['links'] ?? [] as $link) {
            if (($link['rel'] ?? null) === 'approve') {
                return $this->paypal->approvalUrl($link['href'] ?? null);
            }
        }
        abort(502, 'URL di approvazione PayPal non disponibile.');
    }

    private function returnUrl(string $state): string
    {
        $origin = rtrim((string) config('app.url'), '/');
        $parts = parse_url($origin);
        abort_unless(is_array($parts) && in_array($parts['scheme'] ?? '', ['https', 'http'], true) && isset($parts['host'])
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['query']) && ! isset($parts['fragment']), 503, 'URL pubblico del sito non configurato.');

        return $origin.'/?billing='.$state;
    }
}
