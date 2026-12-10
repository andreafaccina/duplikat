<?php

namespace App\Services\Billing;

use App\Models\AuditEntry;
use App\Models\BillingCheckout;
use App\Models\BillingInvoice;
use App\Models\BillingPlan;
use App\Models\BillingPlanChange;
use App\Models\BillingRenewal;
use App\Models\BillingSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class PlanChanges
{
    public const ACTIVE = ['submitting', 'awaiting_payment', 'scheduled', 'awaiting_checkout', 'unknown'];

    public function __construct(private StripeClient $stripe, private ProviderRegistry $providers, private PaymentManager $payments) {}

    public function quote(int $userId, int $planId): BillingPlanChange
    {
        [$subscription, $plan] = DB::transaction(function () use ($userId, $planId): array {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $subscription = BillingSubscription::where('user_id', $userId)->where('status', 'active')->where('paid_until', '>', now())->latest('id')->firstOrFail();
            $this->assertIdle($userId);
            abort_if($subscription->cancel_at_period_end, 409, 'Il rinnovo è già disdetto. Attendi la scadenza per scegliere un nuovo piano.');
            $plan = BillingPlan::whereKey($planId)->where('active', true)->where('code', '!=', 'free')->firstOrFail();
            abort_if($plan->id === $subscription->billing_plan_id, 422, 'Questo è già il piano attuale.');
            abort_unless($plan->currency === $subscription->plan_snapshot['currency'] && $plan->monthly_price_cents > 0, 422, 'Il cambio richiede la stessa valuta del piano attuale.');
            abort_unless($this->providers->get($subscription->provider)['available'], 503, 'Il provider non è disponibile per nuovi piani.');
            abort_unless(match ($subscription->provider) {
                'stripe' => (bool) $plan->stripe_price_id, 'paypal' => (bool) $plan->paypal_plan_id, 'bancasella' => $plan->bancasella_enabled, default => false,
            }, 422, 'Il piano non è disponibile con questo provider.');

            return [$subscription, $plan];
        }, 3);
        $values = ['amount_due_cents' => 0, 'quoted_total_cents' => 0, 'effective_at' => $subscription->paid_until];
        if ($subscription->provider === 'stripe') {
            $remote = $this->stripe->request('GET', '/subscriptions/'.$this->stripe->identifier($subscription->stripe_subscription_id, 'sub'));
            $item = $this->stripeItem($subscription, $remote, $subscription->plan_snapshot);
            abort_if(! empty($remote['pending_update']) || ! empty($remote['schedule']) || ($remote['collection_method'] ?? null) !== 'charge_automatically', 409, 'L’abbonamento richiede una verifica prima del cambio.');
            $this->stripe->assertPrice($this->stripe->request('GET', '/prices/'.$this->stripe->identifier($plan->stripe_price_id, 'price')), $plan->snapshot(), true);
            $at = now()->startOfSecond();
            $preview = $this->stripe->request('POST', '/invoices/create_preview', ['subscription' => $subscription->stripe_subscription_id, 'customer' => $subscription->stripe_customer_id,
                'subscription_details' => ['items' => [['id' => $item['id'], 'price' => $plan->stripe_price_id, 'quantity' => 1]], 'proration_behavior' => 'always_invoice', 'proration_date' => $at->getTimestamp()]]);
            abort_unless(($preview['customer'] ?? null) === $subscription->stripe_customer_id && ($preview['currency'] ?? null) === $plan->currency
                && is_int($preview['total'] ?? null) && abs($preview['total']) <= 100000000 && is_int($preview['amount_due'] ?? null)
                && $preview['amount_due'] >= 0 && $preview['amount_due'] <= 100000000, 502, 'Preventivo del provider non verificabile.');
            $this->assertProrationLines($preview, $subscription->plan_snapshot, $plan->snapshot(), $at->getTimestamp());
            $values = ['amount_due_cents' => $preview['amount_due'], 'quoted_total_cents' => $preview['total'], 'effective_at' => $at,
                'proration_at' => $at, 'provider_item_id' => $this->stripe->identifier($item['id'] ?? null, 'si')];
        }

        return DB::transaction(function () use ($userId, $subscription, $plan, $values): BillingPlanChange {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $current = $subscription->fresh();
            $this->assertIdle($userId);
            abort_unless($current->sync_version === $subscription->sync_version && $this->sameSnapshot($current->plan_snapshot, $subscription->plan_snapshot)
                && $current->status === 'active' && ! $current->cancel_at_period_end && $current->paid_until?->isFuture(), 409, 'Il piano è cambiato. Richiedi un nuovo preventivo.');

            return BillingPlanChange::create([...$values, 'user_id' => $userId, 'billing_subscription_id' => $subscription->id, 'billing_plan_id' => $plan->id,
                'change_key' => (string) Str::uuid(), 'provider' => $subscription->provider, 'status' => 'quoted', 'previous_snapshot' => $subscription->plan_snapshot,
                'target_snapshot' => $plan->snapshot(), 'subscription_version' => $subscription->sync_version, 'expires_at' => now()->addMinutes(15)]);
        }, 3);
    }

    public function store(int $userId, int $quoteId, int $planId, string $requestKey, int $consentAmount, string $currency): BillingPlanChange
    {
        [$change, $send] = DB::transaction(function () use ($userId, $quoteId, $planId, $requestKey, $consentAmount, $currency): array {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $existing = BillingPlanChange::where('user_id', $userId)->where('request_key', $requestKey)->first();
            if ($existing) {
                abort_unless($existing->id === $quoteId && $existing->billing_plan_id === $planId, 409, 'Richiesta già usata per un cambio diverso.');

                return [$existing, false];
            }
            $change = BillingPlanChange::where('user_id', $userId)->findOrFail($quoteId);
            $subscription = BillingSubscription::findOrFail($change->billing_subscription_id);
            abort_unless($change->status === 'quoted' && $change->expires_at->isFuture() && $change->billing_plan_id === $planId
                && $subscription->sync_version === $change->subscription_version && $this->sameSnapshot($subscription->plan_snapshot, $change->previous_snapshot)
                && $subscription->status === 'active' && ! $subscription->cancel_at_period_end && $subscription->paid_until?->isFuture(), 409, 'Preventivo scaduto o impostazioni cambiate. Richiedi un nuovo preventivo.');
            $this->assertIdle($userId);
            $expected = $change->provider === 'stripe' ? $change->amount_due_cents : $change->target_snapshot['monthly_price_cents'];
            abort_unless($consentAmount === $expected && $currency === $change->target_snapshot['currency'], 409, 'Le condizioni del cambio sono cambiate. Controlla il preventivo.');
            $change->update(['request_key' => $requestKey, 'status' => 'submitting', 'consent_at' => now(), 'submitted_at' => now()]);

            return [$change, true];
        }, 3);
        if (! $send) {
            return $change;
        }
        try {
            if ($change->provider !== 'stripe') {
                $this->payments->cancel($userId);
                DB::transaction(function () use ($change): void {
                    User::whereKey($change->user_id)->lockForUpdate()->firstOrFail();
                    $subscription = BillingSubscription::findOrFail($change->billing_subscription_id);
                    abort_unless($subscription->cancel_at_period_end && $subscription->paid_until?->equalTo($change->effective_at), 409, 'La disdetta del vecchio rinnovo richiede una verifica.');
                    $change->refresh()->update(['status' => 'scheduled']);
                }, 3);
            } else {
                $subscription = BillingSubscription::findOrFail($change->billing_subscription_id);
                abort_unless($subscription->sync_version === $change->subscription_version && $subscription->status === 'active' && ! $subscription->cancel_at_period_end,
                    409, 'L’abbonamento è cambiato prima dell’invio. Verifica la richiesta esistente.');
                $remote = $this->stripe->request('POST', '/subscriptions/'.$this->stripe->identifier($subscription->stripe_subscription_id, 'sub'), [
                    'items' => [['id' => $change->provider_item_id, 'price' => $change->target_snapshot['stripe_price_id'], 'quantity' => 1]],
                    'proration_behavior' => 'always_invoice', 'payment_behavior' => 'pending_if_incomplete',
                    'proration_date' => $change->proration_at->getTimestamp(), 'expand' => ['latest_invoice']], 'duplikat-plan-change:'.$change->change_key);
                $this->observeStripe($change, $remote, $subscription);
            }
        } catch (Throwable $exception) {
            BillingPlanChange::whereKey($change->id)->where('status', 'submitting')->update(['status' => 'unknown', 'error_code' => 'provider_confirmation_pending']);
            throw $exception;
        }

        return $change->fresh();
    }

    public function refresh(int $userId, int $id): BillingPlanChange
    {
        $change = BillingPlanChange::where('user_id', $userId)->findOrFail($id);
        if ($change->provider === 'stripe' && in_array($change->status, self::ACTIVE, true)) {
            $subscription = BillingSubscription::findOrFail($change->billing_subscription_id);
            $this->observeStripe($change, $this->stripe->request('GET', '/subscriptions/'.$this->stripe->identifier($subscription->stripe_subscription_id, 'sub'), ['expand' => ['latest_invoice']]), $subscription);
        } elseif ($change->provider !== 'stripe' && in_array($change->status, ['submitting', 'unknown'], true)) {
            $this->payments->cancel($userId);
            DB::transaction(function () use ($change): void {
                User::whereKey($change->user_id)->lockForUpdate()->firstOrFail();
                $subscription = BillingSubscription::findOrFail($change->billing_subscription_id);
                abort_unless($subscription->cancel_at_period_end && $subscription->paid_until?->equalTo($change->effective_at), 409, 'La disdetta del vecchio rinnovo richiede una verifica.');
                $change->refresh()->update(['status' => $change->effective_at->isFuture() ? 'scheduled' : 'awaiting_checkout', 'error_code' => null]);
            }, 3);
        } elseif (in_array($change->status, ['scheduled', 'awaiting_checkout'], true) && ! $change->effective_at->isFuture()) {
            DB::transaction(function () use ($change): void {
                User::whereKey($change->user_id)->lockForUpdate()->firstOrFail();
                $current = $change->fresh();
                $replacement = BillingSubscription::where('user_id', $current->user_id)->where('id', '!=', $current->billing_subscription_id)
                    ->where('provider', $current->provider)->where('billing_plan_id', $current->billing_plan_id)
                    ->where('status', 'active')->where('paid_until', '>', now())->where('created_at', '>=', $current->effective_at)->first();
                $current->update($replacement ? ['status' => 'applied', 'applied_at' => now()] : ['status' => 'awaiting_checkout']);
            }, 3);
        }

        return $change->fresh();
    }

    public function destroy(int $userId, int $id): BillingPlanChange
    {
        return DB::transaction(function () use ($userId, $id): BillingPlanChange {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $change = BillingPlanChange::where('user_id', $userId)->findOrFail($id);
            abort_unless(in_array($change->status, ['quoted', 'scheduled', 'awaiting_checkout', 'cancelled'], true), 409, 'Il cambio ha un esito da verificare e non può essere annullato localmente.');
            $change->update(['status' => 'cancelled']);

            return $change;
        }, 3);
    }

    /** Called under the webhook owner lock; changes quota limits, never usage counters. */
    public function synchronizeStripe(BillingSubscription $subscription, array $remote): void
    {
        $change = BillingPlanChange::where('billing_subscription_id', $subscription->id)->whereIn('status', self::ACTIVE)->latest('id')->first();
        if ($change) {
            $this->observeStripe($change, $remote, $subscription);
            $subscription->refresh();
        }
    }

    /** @return array<string, mixed> */
    public function describe(BillingPlanChange $change): array
    {
        $public = static fn (array $snapshot): array => array_intersect_key($snapshot, array_flip(['id', 'name', 'code', 'currency', 'monthly_price_cents', 'max_copy_pairs', 'monthly_trade_limit']));

        return [...$change->only(['id', 'provider', 'status', 'effective_at', 'expires_at', 'amount_due_cents', 'quoted_total_cents', 'applied_at']),
            'target_plan' => $public($change->target_snapshot), 'previous_plan' => $public($change->previous_snapshot),
            'currency' => $change->target_snapshot['currency'], 'replacement' => $change->provider !== 'stripe',
            'payment_url' => $change->provider === 'stripe' && $change->status === 'awaiting_payment' ? $change->approval_url : null];
    }

    private function assertIdle(int $userId): void
    {
        abort_if(BillingPlanChange::where('user_id', $userId)->whereIn('status', self::ACTIVE)->exists()
            || BillingRenewal::where('user_id', $userId)->whereIn('status', ['submitting', 'unknown'])->exists()
            || BillingCheckout::where('user_id', $userId)->whereIn('status', ['creating', 'open'])->exists(), 409, 'Un pagamento o cambio piano attende verifica. Completa la richiesta esistente.');
    }

    /** Caller holds the owner lock. A replacement cannot overlap paid coverage. */
    public function assertCheckout(int $userId, int $planId, string $provider): void
    {
        $change = BillingPlanChange::where('user_id', $userId)->whereIn('status', self::ACTIVE)->latest('id')->first();
        if (! $change) {
            return;
        }
        $previous = BillingSubscription::findOrFail($change->billing_subscription_id);
        $plan = BillingPlan::findOrFail($planId);
        abort_unless($change->provider !== 'stripe' && in_array($change->status, ['scheduled', 'awaiting_checkout'], true)
            && ! $change->effective_at->isFuture() && $previous->cancel_at_period_end && $previous->paid_until !== null && ! $previous->paid_until->isFuture()
            && $change->provider === $provider && $change->billing_plan_id === $planId && $this->sameSnapshot($change->target_snapshot, $plan->snapshot()),
            409, 'Completa il cambio esistente alla scadenza con le condizioni autorizzate, oppure annulla la richiesta.');
    }

    /** @return array<string, mixed> */
    private function stripeItem(BillingSubscription $subscription, array $remote, array $snapshot): array
    {
        abort_unless(($remote['id'] ?? null) === $subscription->stripe_subscription_id && ($remote['customer'] ?? null) === $subscription->stripe_customer_id
            && ($remote['status'] ?? null) === 'active' && is_array($remote['items']['data'] ?? null)
            && count($remote['items']['data']) === 1 && ($remote['items']['has_more'] ?? true) === false, 502, 'Abbonamento del provider non corrispondente.');
        $item = $remote['items']['data'][0];
        abort_unless(($item['quantity'] ?? null) === 1 && is_array($item['price'] ?? null), 502, 'Voce mensile non verificabile.');
        $this->stripe->assertPrice($item['price'], $snapshot);

        return $item;
    }

    private function assertProrationLines(array $invoice, array $previous, array $target, int $at): void
    {
        $lines = $invoice['lines']['data'] ?? null;
        abort_unless(is_array($lines) && count($lines) >= 1 && count($lines) <= 10 && ($invoice['lines']['has_more'] ?? true) === false, 502, 'Dettagli della prorata incompleti.');
        $targetFound = false;
        foreach ($lines as $line) {
            $price = $line['pricing']['price_details']['price'] ?? $line['price']['id'] ?? null;
            abort_unless(($line['parent']['subscription_item_details']['proration'] ?? $line['proration'] ?? false) === true
                && ($line['quantity'] ?? null) === 1 && is_int($line['amount'] ?? null) && ($line['currency'] ?? null) === $target['currency']
                && ($line['period']['start'] ?? null) === $at && is_int($line['period']['end'] ?? null) && $line['period']['end'] > $at
                && in_array($price, [$previous['stripe_price_id'], $target['stripe_price_id']], true), 502, 'Prorata diversa dalle condizioni autorizzate.');
            $targetFound = $targetFound || $price === $target['stripe_price_id'];
        }
        abort_unless($targetFound, 502, 'Voce del nuovo piano assente nella prorata.');
    }

    private function observeStripe(BillingPlanChange $change, array $remote, BillingSubscription $observed): void
    {
        $subscription = $observed;
        $invoice = $remote['latest_invoice'] ?? null;
        if (is_string($invoice)) {
            $invoice = $this->stripe->request('GET', '/invoices/'.$this->stripe->identifier($invoice, 'in'));
        }
        abort_unless(($remote['id'] ?? null) === $subscription->stripe_subscription_id && ($remote['customer'] ?? null) === $subscription->stripe_customer_id, 502, 'Abbonamento del cambio non corrispondente.');
        if (! is_array($invoice) || ($invoice['billing_reason'] ?? null) !== 'subscription_update') {
            BillingPlanChange::whereKey($change->id)->whereIn('status', self::ACTIVE)->update(['status' => 'unknown', 'error_code' => 'change_invoice_unavailable']);

            return;
        }
        $invoiceId = $this->stripe->identifier($invoice['id'] ?? null, 'in');
        abort_unless(($invoice['customer'] ?? null) === $subscription->stripe_customer_id
            && ($invoice['parent']['subscription_details']['subscription'] ?? $invoice['subscription'] ?? null) === $subscription->stripe_subscription_id
            && ($invoice['currency'] ?? null) === $change->target_snapshot['currency'] && ($invoice['total'] ?? null) === $change->quoted_total_cents
            && ($invoice['amount_due'] ?? null) === $change->amount_due_cents && is_int($invoice['created'] ?? null)
            && $invoice['created'] >= $change->submitted_at->getTimestamp(), 502, 'Pagamento del cambio diverso dal preventivo.');
        $this->assertProrationLines($invoice, $change->previous_snapshot, $change->target_snapshot, $change->proration_at->getTimestamp());
        DB::transaction(function () use ($change, $remote, $invoice, $invoiceId, $observed): void {
            User::whereKey($change->user_id)->lockForUpdate()->firstOrFail();
            $current = $change->fresh();
            if (! in_array($current->status, self::ACTIVE, true)) {
                return;
            }
            abort_if($current->provider_invoice_id !== null && $current->provider_invoice_id !== $invoiceId, 409, 'La conferma del cambio è stata modificata.');
            $subscription = BillingSubscription::findOrFail($current->billing_subscription_id);
            abort_unless($subscription->sync_version === $observed->sync_version && $subscription->status === 'active' && ! $subscription->cancel_at_period_end
                && $subscription->stripe_subscription_id === $observed->stripe_subscription_id && $subscription->stripe_customer_id === $observed->stripe_customer_id,
                409, 'L’abbonamento è cambiato durante la verifica. Aggiorna lo stato prima di proseguire.');
            if (($invoice['status'] ?? null) === 'void' && ($invoice['amount_paid'] ?? null) === 0
                && array_key_exists('pending_update', $remote) && $remote['pending_update'] === null) {
                $item = $this->stripeItem($subscription, $remote, $current->previous_snapshot);
                abort_unless(($item['id'] ?? null) === $current->provider_item_id && $this->sameSnapshot($subscription->plan_snapshot, $current->previous_snapshot),
                    409, 'Il piano precedente non è confermato: verifica il cambio prima di procedere.');
                $current->update(['status' => 'cancelled', 'provider_invoice_id' => $invoiceId, 'approval_url' => null, 'error_code' => null]);
                AuditEntry::create(['user_id' => $current->user_id, 'action' => 'billing.plan_change_voided', 'context' => ['change_id' => $current->id, 'provider_invoice_id' => $invoiceId]]);

                return;
            }
            $paymentUrl = null;
            if (is_string($invoice['hosted_invoice_url'] ?? null)) {
                $parts = parse_url($invoice['hosted_invoice_url']);
                if (is_array($parts) && ($parts['scheme'] ?? null) === 'https' && ($parts['host'] ?? null) === 'invoice.stripe.com'
                    && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port'])) {
                    $paymentUrl = $invoice['hosted_invoice_url'];
                }
            }
            $current->update(['provider_invoice_id' => $invoiceId, 'status' => 'awaiting_payment', 'approval_url' => $paymentUrl]);
            if (($invoice['status'] ?? null) !== 'paid' || ($invoice['amount_remaining'] ?? null) !== 0 || ! empty($remote['pending_update'])) {
                return;
            }
            $item = $this->stripeItem($subscription, $remote, $current->target_snapshot);
            abort_unless(($item['id'] ?? null) === $current->provider_item_id && $this->sameSnapshot($subscription->plan_snapshot, $current->previous_snapshot)
                && ($invoice['amount_paid'] ?? null) === $current->amount_due_cents && is_int($invoice['status_transitions']['paid_at'] ?? null)
                && $invoice['status_transitions']['paid_at'] >= $current->submitted_at->getTimestamp()
                && $invoice['status_transitions']['paid_at'] <= now()->addMinutes(5)->getTimestamp(), 502, 'La conferma del nuovo piano non è verificabile.');
            $subscription->update(['billing_plan_id' => $current->billing_plan_id, 'stripe_price_id' => $current->target_snapshot['stripe_price_id'],
                'plan_snapshot' => $current->target_snapshot, 'sync_version' => $subscription->sync_version + 1]);
            $current->update(['status' => 'applied', 'applied_at' => now(), 'error_code' => null]);
            $existingInvoice = BillingInvoice::where('provider', 'stripe')->where('provider_invoice_id', $invoiceId)->first();
            abort_if($existingInvoice && ($existingInvoice->user_id !== $current->user_id || $existingInvoice->billing_subscription_id !== $subscription->id), 409, 'Pagamento appartenente a un altro abbonamento.');
            $record = BillingInvoice::updateOrCreate(['provider' => 'stripe', 'provider_invoice_id' => $invoiceId], ['stripe_invoice_id' => $invoiceId,
                'user_id' => $current->user_id, 'billing_subscription_id' => $subscription->id, 'amount_paid' => $invoice['amount_paid'],
                'currency' => $current->target_snapshot['currency'], 'status' => 'paid', 'paid_at' => CarbonImmutable::createFromTimestamp($invoice['status_transitions']['paid_at']), 'hosted_invoice_url' => $paymentUrl]);
            app(PaymentReceipts::class)->record($record);
            AuditEntry::create(['user_id' => $current->user_id, 'action' => 'billing.plan_change_applied', 'context' => ['change_id' => $current->id, 'invoice_id' => $record->id]]);
        }, 3);
    }

    /** JSON object ordering differs between SQLite and MySQL; scalar types and list ordering remain authoritative. */
    private function sameSnapshot(array $left, array $right): bool
    {
        $canonical = function (mixed $value) use (&$canonical): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            return array_map($canonical, $value);
        };

        return $canonical($left) === $canonical($right);
    }
}
