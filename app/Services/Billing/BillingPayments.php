<?php

namespace App\Services\Billing;

use App\Models\AuditEntry;
use App\Models\BillingCheckout;
use App\Models\BillingPlan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BillingPayments
{
    public function __construct(private StripeClient $stripe, private CheckoutGuard $guard) {}

    public function checkout(int $userId, int $planId, string $requestKey): string
    {
        abort_unless($this->stripe->configured(), 503, 'Pagamenti non configurati sul server.');
        $this->resolveExpiredCheckout($userId);
        $checkout = DB::transaction(function () use ($userId, $planId, $requestKey): BillingCheckout {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $existing = BillingCheckout::where('user_id', $userId)->where('request_key', $requestKey)->first();
            if ($existing) {
                abort_unless($existing->provider === 'stripe', 409, 'Richiesta già utilizzata con un provider diverso.');
                abort_unless($existing->billing_plan_id === $planId, 409, 'Richiesta di pagamento già utilizzata per un piano diverso.');
                abort_unless(in_array($existing->status, ['creating', 'open'], true) && $existing->expires_at?->isFuture(), 409, 'Checkout concluso o scaduto. Avvia una nuova richiesta.');

                return $existing;
            }
            $pending = BillingCheckout::where('user_id', $userId)->whereIn('status', ['creating', 'open'])->first();
            if ($pending) {
                abort_unless($pending->provider === 'stripe' && $pending->billing_plan_id === $planId && $pending->status === 'open' && $pending->expires_at?->isFuture(), 409, 'Un checkout è già in preparazione o attende verifica. Riprendi la richiesta esistente.');

                return $pending;
            }
            $plan = BillingPlan::whereKey($planId)->where('active', true)->where('code', '!=', 'free')->firstOrFail();
            abort_unless($plan->monthly_price_cents > 0 && $plan->stripe_price_id, 422, 'Piano a pagamento non configurato.');
            $this->guard->assertCanCreate($userId);

            return BillingCheckout::create([
                'provider' => 'stripe', 'user_id' => $userId, 'billing_plan_id' => $plan->id, 'request_key' => $requestKey, 'checkout_key' => (string) Str::uuid(),
                'plan_snapshot' => $plan->only(['name', 'code', 'currency', 'monthly_price_cents', 'max_copy_pairs', 'monthly_trade_limit', 'stripe_price_id']),
                'status' => 'creating', 'expires_at' => now()->addHour(),
            ]);
        }, 3);
        if ($checkout->status === 'open' && $checkout->url) {
            return $this->stripe->hostedUrl($checkout->url, 'checkout.stripe.com');
        }
        $snapshot = $checkout->plan_snapshot;
        $priceId = $this->stripe->identifier($snapshot['stripe_price_id'] ?? null, 'price');
        $this->stripe->assertPrice($this->stripe->request('GET', '/prices/'.$priceId), $snapshot, true);
        $customer = $this->customer($userId);
        $session = $this->stripe->request('POST', '/checkout/sessions', [
            'mode' => 'subscription', 'customer' => $customer,
            'line_items' => [['price' => $priceId, 'quantity' => 1]],
            'client_reference_id' => $checkout->checkout_key,
            'metadata' => ['checkout_key' => $checkout->checkout_key],
            'subscription_data' => ['metadata' => ['checkout_key' => $checkout->checkout_key]],
            'success_url' => $this->returnUrl('success'), 'cancel_url' => $this->returnUrl('cancelled'),
            'expires_at' => $checkout->expires_at->getTimestamp(),
        ], 'duplikat-checkout:'.$checkout->checkout_key);
        $sessionId = $this->stripe->identifier($session['id'] ?? null, 'cs');
        $url = $this->stripe->hostedUrl($session['url'] ?? null, 'checkout.stripe.com');
        abort_unless(($session['mode'] ?? null) === 'subscription' && ($session['customer'] ?? null) === $customer, 502, 'Checkout del provider non corrispondente.');
        DB::transaction(function () use ($userId, $checkout, $sessionId, $url): void {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $locked = BillingCheckout::where('user_id', $userId)->findOrFail($checkout->id);
            abort_if($locked->stripe_session_id && $locked->stripe_session_id !== $sessionId, 409, 'Checkout modificato durante la preparazione.');
            $locked->update(['stripe_session_id' => $sessionId, 'provider_session_id' => $sessionId, 'provider_customer_id' => User::findOrFail($userId)->stripe_customer_id,
                'url' => $url, 'status' => $locked->status === 'completed' ? 'completed' : 'open', 'error_code' => null]);
            AuditEntry::create(['user_id' => $userId, 'action' => 'billing.checkout_prepared', 'context' => ['checkout_id' => $locked->id]]);
        }, 3);

        return $url;
    }

    public function portal(int $userId): string
    {
        $user = User::findOrFail($userId);
        abort_unless($user->stripe_customer_id, 422, 'Nessun cliente di pagamento associato.');
        $configurationId = config('billing.stripe.portal_configuration_id');
        abort_unless(is_string($configurationId) && preg_match('/^bpc_[A-Za-z0-9_]{1,220}$/D', $configurationId), 503, 'Configurazione del portale pagamenti assente.');
        $configuration = $this->stripe->request('GET', '/billing_portal/configurations/'.$configurationId);
        abort_unless(($configuration['id'] ?? null) === $configurationId && ($configuration['active'] ?? null) === true
            && ($configuration['features']['subscription_update']['enabled'] ?? null) === false
            && ($configuration['features']['subscription_cancel']['enabled'] ?? null) === true
            && ($configuration['features']['subscription_cancel']['mode'] ?? null) === 'at_period_end', 503, 'Il portale deve disabilitare i cambi piano e annullare solo a fine periodo.');
        $session = $this->stripe->request('POST', '/billing_portal/sessions', [
            'customer' => $this->stripe->identifier($user->stripe_customer_id, 'cus'),
            'return_url' => $this->returnUrl('portal'), 'configuration' => $configurationId,
        ]);

        return $this->stripe->hostedUrl($session['url'] ?? null, 'billing.stripe.com');
    }

    private function resolveExpiredCheckout(int $userId): void
    {
        $checkout = BillingCheckout::where('user_id', $userId)->where('provider', 'stripe')->whereIn('status', ['creating', 'open'])->first();
        if (! $checkout || $checkout->expires_at?->isFuture()) {
            return;
        }
        abort_unless($checkout->stripe_session_id, 409, 'Esito della preparazione checkout da verificare. Nessun altro pagamento verrà avviato.');
        $session = $this->stripe->request('GET', '/checkout/sessions/'.$this->stripe->identifier($checkout->stripe_session_id, 'cs'));
        $owner = User::findOrFail($userId);
        abort_unless(($session['id'] ?? null) === $checkout->stripe_session_id && ($session['customer'] ?? null) === $owner->stripe_customer_id
            && ($session['metadata']['checkout_key'] ?? null) === $checkout->checkout_key, 502, 'Checkout del provider non corrispondente.');
        abort_unless(in_array($session['status'] ?? null, ['expired', 'complete', 'open'], true), 502, 'Stato del checkout non valido.');
        DB::transaction(function () use ($userId, $checkout, $session): void {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $locked = BillingCheckout::where('user_id', $userId)->findOrFail($checkout->id);
            if (! in_array($locked->status, ['creating', 'open'], true) || $locked->stripe_session_id !== $checkout->stripe_session_id) {
                return;
            }
            if ($session['status'] === 'expired') {
                $locked->update(['status' => 'expired']);
            } elseif ($session['status'] === 'complete') {
                $subscriptionId = $this->stripe->identifier($session['subscription'] ?? null, 'sub');
                $locked->update(['status' => 'completed', 'stripe_subscription_id' => $subscriptionId, 'provider_subscription_id' => $subscriptionId]);
            }
        }, 3);
    }

    private function customer(int $userId): string
    {
        $user = User::findOrFail($userId);
        if ($user->stripe_customer_id) {
            return $this->stripe->identifier($user->stripe_customer_id, 'cus');
        }
        $reference = hash_hmac('sha256', 'billing-customer:'.$userId, (string) config('app.key'));
        $remote = $this->stripe->request('POST', '/customers', ['metadata' => ['duplikat_reference' => $reference]], 'duplikat-customer:'.$reference);
        $customer = $this->stripe->identifier($remote['id'] ?? null, 'cus');

        return DB::transaction(function () use ($userId, $customer): string {
            $locked = User::whereKey($userId)->lockForUpdate()->firstOrFail();
            abort_if($locked->stripe_customer_id && $locked->stripe_customer_id !== $customer, 409, 'Cliente di pagamento modificato.');
            $locked->forceFill(['stripe_customer_id' => $customer])->save();

            return $customer;
        }, 3);
    }

    private function returnUrl(string $state): string
    {
        $origin = rtrim((string) config('app.url'), '/');
        $url = parse_url($origin);
        abort_unless(is_array($url) && in_array($url['scheme'] ?? '', ['https', 'http'], true) && isset($url['host'])
            && ! isset($url['user']) && ! isset($url['pass']) && ! isset($url['query']) && ! isset($url['fragment']), 503, 'URL pubblico del sito non configurato.');

        return $origin.'/?billing='.$state;
    }
}
