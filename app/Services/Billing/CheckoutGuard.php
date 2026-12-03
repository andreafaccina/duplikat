<?php

namespace App\Services\Billing;

use App\Models\BillingCheckout;
use App\Models\BillingRenewal;
use App\Models\BillingSubscription;
use Illuminate\Support\Facades\DB;
use LogicException;

class CheckoutGuard
{
    /** Caller holds the owner row lock. A clock expiry alone never clears a payment attempt. */
    public function assertCanCreate(int $userId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Checkout creation must hold the owner transaction.');
        }
        BillingSubscription::where('user_id', $userId)->whereIn('provider', ['paypal', 'bancasella'])->where('cancel_at_period_end', true)
            ->whereIn('provider_status', ['CANCELLED', 'CANCELED', 'EXPIRED', 'cancelled', 'canceled', 'expired'])
            ->where('paid_until', '<=', now())->where('status', 'active')->update(['status' => 'canceled']);
        abort_if(BillingRenewal::where('user_id', $userId)->whereIn('status', ['submitting', 'unknown'])->exists(),
            409, 'Un rinnovo precedente ha esito incerto. Attendi la verifica prima di aprire un nuovo abbonamento.');
        abort_if(BillingSubscription::where('user_id', $userId)->whereNotIn('status', ['canceled', 'incomplete_expired'])->exists(),
            409, 'Esiste già un abbonamento da gestire o verificare. Non verrà aperto un secondo abbonamento.');
        abort_if(BillingCheckout::where('user_id', $userId)->whereIn('status', ['creating', 'open'])->exists(),
            409, 'Un pagamento attende verifica; non verrà avviato un altro abbonamento.');
        $unresolved = BillingCheckout::where('user_id', $userId)->where('status', 'completed')->whereNotExists(function ($query): void {
            $query->selectRaw('1')->from('billing_subscriptions as subscription')
                ->whereColumn('subscription.user_id', 'billing_checkouts.user_id')->whereColumn('subscription.provider', 'billing_checkouts.provider')
                ->whereIn('subscription.status', ['canceled', 'incomplete_expired'])
                ->where(function ($identifiers): void {
                    $identifiers->whereColumn('subscription.provider_subscription_id', 'billing_checkouts.provider_subscription_id')
                        ->orWhere(function ($legacy): void {
                            $legacy->where('subscription.provider', 'stripe')->whereColumn('subscription.stripe_subscription_id', 'billing_checkouts.stripe_subscription_id');
                        });
                });
        })->exists();
        abort_if($unresolved, 409, 'Pagamento completato in attesa di sincronizzazione. Attendi la conferma prima di un nuovo acquisto.');
    }
}
