<?php

namespace App\Http\Controllers;

use App\Models\BillingCheckout;
use App\Models\BillingInvoice;
use App\Models\BillingPlan;
use App\Models\BillingPlanChange;
use App\Models\BillingReceipt;
use App\Models\BillingSubscription;
use App\Services\Billing\Entitlements;
use App\Services\Billing\PaymentManager;
use App\Services\Billing\PlanChanges;
use App\Services\Billing\ProviderRegistry;
use App\Services\Billing\RenewalAlerts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BillingController extends Controller
{
    public function index(Request $request, ProviderRegistry $registry, Entitlements $entitlements, RenewalAlerts $renewalAlerts): JsonResponse
    {
        $userId = $request->user()->id;
        $subscription = BillingSubscription::where('user_id', $userId)->latest('id')->first();
        $pending = BillingCheckout::where('user_id', $userId)->whereIn('status', ['creating', 'open'])->latest('id')->first();
        $providers = $registry->all();
        $plans = BillingPlan::where('active', true)->orderBy('monthly_price_cents')->get()->map(function (BillingPlan $plan): array {
            $supported = [];
            if ($plan->stripe_price_id) {
                $supported[] = 'stripe';
            }
            if ($plan->paypal_plan_id) {
                $supported[] = 'paypal';
            }
            if ($plan->bancasella_enabled) {
                $supported[] = 'bancasella';
            }

            return [...$plan->only(['id', 'code', 'name', 'currency', 'monthly_price_cents', 'max_copy_pairs', 'monthly_trade_limit']), 'supported_providers' => $supported];
        });

        return response()->json([
            'configured' => collect($providers)->contains('available', true), 'stripe_mode' => config('billing.stripe.mode'),
            'providers' => $providers, 'plans' => $plans,
            'entitlement' => $entitlements->summary($userId),
            'renewal' => $renewalAlerts->forUser($userId)['renewal'],
            'plan_changes' => BillingPlanChange::where('user_id', $userId)->where('status', '!=', 'quoted')->latest('id')->limit(10)->get()->map(fn (BillingPlanChange $change): array => app(PlanChanges::class)->describe($change)),
            'receipts' => BillingReceipt::where('user_id', $userId)->latest('id')->limit(50)->get(['id', 'billing_invoice_id', 'provider', 'provider_reference', 'amount_cents', 'currency', 'paid_at', 'delivery_status']),
            'subscription' => $subscription?->only(['provider', 'provider_status', 'status', 'paid_until', 'current_period_end', 'cancel_at_period_end', 'plan_snapshot']),
            'invoices' => BillingInvoice::where('user_id', $userId)->latest('id')->limit(50)->get(['id', 'provider', 'amount_paid', 'currency', 'status', 'paid_at', 'hosted_invoice_url', 'created_at']),
            'pending_checkout' => $pending ? ['provider' => $pending->provider, 'plan_id' => $pending->billing_plan_id, 'idempotency_key' => $pending->request_key, 'status' => $pending->status, 'expires_at' => $pending->expires_at, 'url' => $pending->url,
                'plan_snapshot' => array_intersect_key($pending->plan_snapshot, array_flip(['name', 'code', 'currency', 'monthly_price_cents', 'max_copy_pairs', 'monthly_trade_limit']))] : null,
        ])->header('Cache-Control', 'no-store');
    }

    public function checkout(Request $request, PaymentManager $payments): JsonResponse
    {
        $data = $request->validate(['plan_id' => 'required|integer|min:1', 'idempotency_key' => 'required|uuid',
            'provider' => 'sometimes|required|in:stripe,paypal,bancasella', 'consent_recurring' => 'sometimes|required|boolean',
            'consent_amount_cents' => 'required_if:provider,bancasella|integer|min:1|max:100000000',
            'consent_currency' => 'required_if:provider,bancasella|in:eur,usd,gbp']);

        return response()->json(['url' => $payments->checkout($request->user()->id, (int) $data['plan_id'], $data['idempotency_key'], $data['provider'] ?? 'stripe', (bool) ($data['consent_recurring'] ?? false),
            isset($data['consent_amount_cents']) ? (int) $data['consent_amount_cents'] : null, $data['consent_currency'] ?? null)])->header('Cache-Control', 'no-store');
    }

    public function portal(Request $request, PaymentManager $payments): JsonResponse
    {
        return response()->json(['url' => $payments->portal($request->user()->id)])->header('Cache-Control', 'no-store');
    }

    public function cancel(Request $request, PaymentManager $payments): JsonResponse
    {
        $payments->cancel($request->user()->id);

        return response()->json(['message' => 'Rinnovo annullato; la copertura già pagata resta disponibile fino alla scadenza.'])->header('Cache-Control', 'no-store');
    }
}
