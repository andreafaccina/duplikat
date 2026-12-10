<?php

namespace App\Services\Billing;

use App\Models\BillingCheckout;
use App\Models\BillingSubscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PaymentManager
{
    public function __construct(private ProviderRegistry $providers, private BillingPayments $stripe, private PayPalPayments $paypal, private AxervePayments $axerve) {}

    public function checkout(int $userId, int $planId, string $requestKey, string $provider, bool $consentRecurring = false, ?int $consentAmount = null, ?string $consentCurrency = null): string
    {
        $setting = $this->providers->get($provider);
        abort_unless($setting['enabled'], 422, 'Questo provider non è attivo per i nuovi abbonamenti.');
        abort_unless($setting['configured'], 503, 'Provider pagamenti da configurare sul server.');
        DB::transaction(function () use ($userId, $planId, $requestKey, $provider): void {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            app(PlanChanges::class)->assertCheckout($userId, $planId, $provider);
            $existing = BillingCheckout::where('user_id', $userId)->where('request_key', $requestKey)->first();
            abort_if($existing && ($existing->provider !== $provider || $existing->billing_plan_id !== $planId), 409, 'Richiesta già utilizzata per un piano o provider differente.');
            $foreignPending = BillingCheckout::where('user_id', $userId)->where('provider', '!=', $provider)->whereIn('status', ['creating', 'open'])->exists();
            abort_if($foreignPending, 409, 'Un pagamento presso un altro provider attende verifica. Completa o risolvi prima la richiesta esistente.');
        }, 3);

        return match ($provider) {
            'stripe' => $this->stripe->checkout($userId, $planId, $requestKey),
            'paypal' => $this->paypal->checkout($userId, $planId, $requestKey),
            'bancasella' => $this->axerve->checkout($userId, $planId, $requestKey, $consentRecurring, $consentAmount, $consentCurrency),
        };
    }

    public function portal(int $userId): string
    {
        $subscription = BillingSubscription::where('user_id', $userId)->latest('id')->first();
        abort_if($subscription && $subscription->provider !== 'stripe', 422, 'Gestisci la disdetta da questa pagina; il provider non offre il portale Stripe.');

        return $this->stripe->portal($userId);
    }

    public function cancel(int $userId): void
    {
        $subscription = BillingSubscription::where('user_id', $userId)->latest('id')->firstOrFail();
        match ($subscription->provider) {
            'paypal' => $this->paypal->cancel($userId),
            'bancasella' => $this->axerve->cancel($userId),
            default => abort(422, 'Per Stripe usa il portale clienti per annullare il rinnovo.'),
        };
    }
}
