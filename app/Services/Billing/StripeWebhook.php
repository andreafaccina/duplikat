<?php

namespace App\Services\Billing;

use App\Models\AuditEntry;
use App\Models\BillingCheckout;
use App\Models\BillingInvoice;
use App\Models\BillingSubscription;
use App\Models\BillingWebhookEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use JsonException;

class StripeWebhook
{
    private const TYPES = ['checkout.session.completed', 'customer.subscription.created', 'customer.subscription.updated', 'customer.subscription.deleted', 'invoice.paid', 'invoice.payment_failed'];

    public function __construct(private StripeClient $stripe) {}

    public function handle(#[\SensitiveParameter] string $body, #[\SensitiveParameter] string $signature): void
    {
        $event = $this->verify($body, $signature);
        $receipt = BillingWebhookEvent::firstOrCreate(['stripe_event_id' => $event['id']], [
            'provider' => 'stripe', 'provider_event_id' => $event['id'], 'type' => $event['type'], 'payload_hash' => hash('sha256', $body), 'status' => 'received', 'stripe_created' => $event['created'],
        ]);
        abort_unless(hash_equals($receipt->payload_hash, hash('sha256', $body)), 409, 'Evento già ricevuto con contenuto differente.');
        if ($receipt->status === 'processed') {
            return;
        }
        if (! in_array($event['type'], self::TYPES, true)) {
            $receipt->update(['status' => 'processed']);

            return;
        }
        $object = $event['data']['object'];
        $type = $event['type'];
        $subscriptionId = $this->subscriptionId($type, $object);
        if ($subscriptionId === null) {
            $receipt->update(['status' => 'processed']);

            return;
        }
        $existing = BillingSubscription::where('stripe_subscription_id', $subscriptionId)->first();
        $checkout = $existing ? BillingCheckout::where('user_id', $existing->user_id)->where('stripe_subscription_id', $subscriptionId)->first() : null;
        $checkoutKey = $object['metadata']['checkout_key'] ?? $object['parent']['subscription_details']['metadata']['checkout_key'] ?? null;
        if (! $checkout && is_string($checkoutKey)) {
            $checkout = BillingCheckout::where('checkout_key', $checkoutKey)->first();
        }
        if (! $checkout && ! $existing) {
            $bootstrap = $this->canonical($subscriptionId);
            $checkoutKey = $bootstrap['metadata']['checkout_key'] ?? null;
            $checkout = is_string($checkoutKey) ? BillingCheckout::where('checkout_key', $checkoutKey)->first() : null;
        }
        if (! $checkout && ! $existing) {
            $receipt->update(['status' => 'processed']);

            return;
        }
        $userId = $existing?->user_id ?? $checkout->user_id;
        $reservation = DB::transaction(function () use ($userId, $receipt, $event, $checkout, $subscriptionId, $object, $type): ?array {
            $user = User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $receipt->refresh();
            if ($receipt->status === 'processed') {
                return null;
            }
            abort_unless($user->stripe_customer_id, 422, 'Cliente di pagamento non associato.');
            if (isset($object['customer'])) {
                abort_unless($this->stripe->identifier($object['customer'], 'cus') === $user->stripe_customer_id, 422, 'Cliente di pagamento non corrispondente.');
            }
            if ($checkout) {
                $checkout->refresh();
                abort_unless($checkout->user_id === $userId && (! $checkout->stripe_subscription_id || $checkout->stripe_subscription_id === $subscriptionId), 422, 'Abbonamento del checkout non corrispondente.');
                if ($type === 'checkout.session.completed') {
                    abort_unless(! $checkout->stripe_session_id || $checkout->stripe_session_id === ($object['id'] ?? null), 422, 'Sessione di pagamento non corrispondente.');
                }
            }
            $subscription = BillingSubscription::where('stripe_subscription_id', $subscriptionId)->first();
            if (! $subscription) {
                abort_unless($checkout, 422, 'Checkout di origine non trovato.');
                abort_if(BillingSubscription::where('user_id', $userId)->whereNotIn('status', ['canceled', 'incomplete_expired'])->exists(), 409, 'Un altro abbonamento è già associato al cliente.');
                $subscription = BillingSubscription::create([
                    'provider' => 'stripe', 'provider_subscription_id' => $subscriptionId, 'provider_customer_id' => $user->stripe_customer_id,
                    'user_id' => $userId, 'billing_plan_id' => $checkout->billing_plan_id, 'stripe_subscription_id' => $subscriptionId,
                    'stripe_customer_id' => $user->stripe_customer_id, 'stripe_price_id' => $checkout->plan_snapshot['stripe_price_id'],
                    'plan_snapshot' => $checkout->plan_snapshot, 'status' => 'incomplete', 'sync_version' => 0,
                ]);
            }
            abort_unless($subscription->user_id === $userId && $subscription->stripe_customer_id === $user->stripe_customer_id, 422, 'Proprietario dell’abbonamento non corrispondente.');
            if ($subscription->last_event_created !== null && $event['created'] < $subscription->last_event_created) {
                if (str_starts_with($type, 'invoice.')) {
                    return ['id' => $subscription->id, 'version' => null, 'user_id' => $userId, 'history_only' => true];
                }
                $receipt->update(['status' => 'processed']);

                return null;
            }
            $subscription->update(['sync_version' => $subscription->sync_version + 1, 'last_event_created' => $event['created']]);

            return ['id' => $subscription->id, 'version' => $subscription->sync_version, 'user_id' => $userId];
        }, 3);
        if ($reservation === null) {
            return;
        }
        if ($reservation['history_only'] ?? false) {
            $historicalInvoice = $this->stripe->request('GET', '/invoices/'.$this->stripe->identifier($object['id'] ?? null, 'in'));
            DB::transaction(function () use ($reservation, $receipt, $historicalInvoice): void {
                User::whereKey($reservation['user_id'])->lockForUpdate()->firstOrFail();
                $this->recordInvoice($historicalInvoice, BillingSubscription::findOrFail($reservation['id']));
                $receipt->update(['status' => 'processed']);
            }, 3);

            return;
        }
        $remote = $this->canonical($subscriptionId);
        $latestInvoice = $remote['latest_invoice'] ?? null;
        if (is_string($latestInvoice)) {
            $latestInvoice = $this->stripe->request('GET', '/invoices/'.$this->stripe->identifier($latestInvoice, 'in'));
        }
        $eventInvoice = str_starts_with($type, 'invoice.') ? $this->stripe->request('GET', '/invoices/'.$this->stripe->identifier($object['id'] ?? null, 'in')) : null;
        DB::transaction(function () use ($reservation, $receipt, $remote, $latestInvoice, $eventInvoice, $checkout, $subscriptionId): void {
            $user = User::whereKey($reservation['user_id'])->lockForUpdate()->firstOrFail();
            $subscription = BillingSubscription::findOrFail($reservation['id']);
            if ($subscription->sync_version !== $reservation['version']) {
                $receipt->update(['status' => 'processed']);

                return;
            }
            abort_unless(($remote['id'] ?? null) === $subscriptionId && $this->stripe->identifier($remote['customer'] ?? null, 'cus') === $user->stripe_customer_id, 422, 'Abbonamento del provider non corrispondente.');
            app(PlanChanges::class)->synchronizeStripe($subscription, $remote);
            $items = $remote['items']['data'] ?? [];
            abort_unless(is_array($items) && count($items) === 1 && ($remote['items']['has_more'] ?? false) === false, 422, 'Il piano richiede una sola voce mensile.');
            $item = $items[0];
            abort_unless(($item['quantity'] ?? null) === 1 && is_array($item['price'] ?? null), 422, 'Quantità del piano non valida.');
            $this->stripe->assertPrice($item['price'], $subscription->plan_snapshot);
            $periodEnd = $item['current_period_end'] ?? $remote['current_period_end'] ?? null;
            abort_unless(is_int($periodEnd) && $periodEnd > 0, 422, 'Scadenza dell’abbonamento non valida.');
            $status = $remote['status'] ?? '';
            abort_unless(in_array($status, ['active', 'incomplete', 'incomplete_expired', 'trialing', 'past_due', 'canceled', 'unpaid', 'paused'], true), 422, 'Stato dell’abbonamento non valido.');
            $paidUntil = $subscription->paid_until;
            if (is_array($latestInvoice)) {
                $paidEnd = $this->invoicePeriod($latestInvoice, $subscription);
                if ($status === 'active' && ($latestInvoice['status'] ?? null) === 'paid' && $paidEnd !== null) {
                    $paidUntil = CarbonImmutable::createFromTimestamp(min($periodEnd, $paidEnd));
                }
                $this->recordInvoice($latestInvoice, $subscription);
            }
            if (is_array($eventInvoice)) {
                $this->recordInvoice($eventInvoice, $subscription);
            }
            $subscription->update([
                'status' => $status, 'provider_status' => $status, 'paid_until' => $paidUntil, 'current_period_end' => CarbonImmutable::createFromTimestamp($periodEnd),
                'cancel_at_period_end' => ($remote['cancel_at_period_end'] ?? false) === true,
            ]);
            if ($checkout) {
                $checkout->update(['stripe_subscription_id' => $subscriptionId, 'provider_subscription_id' => $subscriptionId, 'status' => 'completed']);
            }
            $receipt->update(['status' => 'processed']);
            AuditEntry::create(['user_id' => $user->id, 'action' => 'billing.subscription_synchronized', 'context' => ['subscription_id' => $subscription->id, 'status' => $status, 'event_id' => $receipt->stripe_event_id]]);
        }, 3);
    }

    /** @return array<string, mixed> */
    private function verify(string $body, string $signature): array
    {
        $secret = (string) config('billing.stripe.webhook_secret');
        abort_unless(str_starts_with($secret, 'whsec_') && strlen($secret) > 10, 503, 'Webhook pagamenti non configurato.');
        abort_if(strlen($body) > 262144 || strlen($signature) > 4096, 413, 'Notifica di pagamento troppo grande.');
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $signature) as $entry) {
            $parts = explode('=', trim($entry), 2);
            if (count($parts) !== 2) {
                continue;
            }
            if ($parts[0] === 't' && ctype_digit($parts[1])) {
                abort_if($timestamp !== null, 400, 'Firma di pagamento non valida.');
                $timestamp = (int) $parts[1];
            } elseif ($parts[0] === 'v1' && preg_match('/^[a-f0-9]{64}$/D', $parts[1])) {
                $signatures[] = $parts[1];
            }
        }
        abort_unless($timestamp !== null && abs(now()->getTimestamp() - $timestamp) <= 300, 400, 'Firma di pagamento non valida o scaduta.');
        $expected = hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        $valid = false;
        foreach ($signatures as $candidate) {
            $valid = hash_equals($expected, $candidate) || $valid;
        }
        abort_unless($valid, 400, 'Firma di pagamento non valida.');
        try {
            $event = json_decode($body, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            abort(400, 'Notifica di pagamento non valida.');
        }
        abort_unless(is_array($event) && is_string($event['id'] ?? null) && preg_match('/^evt_[A-Za-z0-9_]{1,220}$/D', $event['id'])
            && is_string($event['type'] ?? null) && strlen($event['type']) <= 100 && is_int($event['created'] ?? null)
            && is_array($event['data']['object'] ?? null) && ($event['livemode'] ?? null) === (config('billing.stripe.mode') === 'live'), 400, 'Notifica di pagamento non valida.');

        return $event;
    }

    /** @param array<string, mixed> $object */
    private function subscriptionId(string $type, array $object): ?string
    {
        $value = str_starts_with($type, 'customer.subscription.') ? ($object['id'] ?? null)
            : ($object['subscription'] ?? $object['parent']['subscription_details']['subscription'] ?? null);

        return $value === null ? null : $this->stripe->identifier($value, 'sub');
    }

    /** @return array<string, mixed> */
    private function canonical(string $subscriptionId): array
    {
        return $this->stripe->request('GET', '/subscriptions/'.$subscriptionId, ['expand' => ['latest_invoice']]);
    }

    /** @param array<string, mixed> $invoice */
    private function invoicePeriod(array $invoice, BillingSubscription $subscription): ?int
    {
        $customer = $this->stripe->identifier($invoice['customer'] ?? null, 'cus');
        $remoteSubscription = $invoice['subscription'] ?? $invoice['parent']['subscription_details']['subscription'] ?? null;
        abort_unless($customer === $subscription->stripe_customer_id && $this->stripe->identifier($remoteSubscription, 'sub') === $subscription->stripe_subscription_id
            && ($invoice['currency'] ?? null) === $subscription->plan_snapshot['currency'], 422, 'Fattura dell’abbonamento non corrispondente.');
        $period = null;
        foreach ($invoice['lines']['data'] ?? [] as $line) {
            $price = $line['price']['id'] ?? $line['pricing']['price_details']['price'] ?? null;
            if ($price === $subscription->stripe_price_id && ($line['quantity'] ?? null) === 1 && is_int($line['period']['end'] ?? null)
                && ! ($line['proration'] ?? $line['parent']['subscription_item_details']['proration'] ?? false)) {
                $period = $period === null ? $line['period']['end'] : min($period, $line['period']['end']);
            }
        }

        return $period;
    }

    /** @param array<string, mixed> $invoice */
    private function recordInvoice(array $invoice, BillingSubscription $subscription): void
    {
        $this->invoicePeriod($invoice, $subscription);
        $id = $this->stripe->identifier($invoice['id'] ?? null, 'in');
        abort_unless(is_int($invoice['amount_paid'] ?? null) && $invoice['amount_paid'] >= 0 && is_string($invoice['status'] ?? null), 422, 'Dati della fattura non validi.');
        $existing = BillingInvoice::where('stripe_invoice_id', $id)->first();
        abort_if($existing && ($existing->user_id !== $subscription->user_id || $existing->billing_subscription_id !== $subscription->id), 422, 'Proprietario della fattura non corrispondente.');
        $url = null;
        if (is_string($invoice['hosted_invoice_url'] ?? null)) {
            $parts = parse_url($invoice['hosted_invoice_url']);
            if (is_array($parts) && ($parts['scheme'] ?? null) === 'https' && ($parts['host'] ?? null) === 'invoice.stripe.com' && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port'])) {
                $url = $invoice['hosted_invoice_url'];
            }
        }
        $paidAt = $invoice['status_transitions']['paid_at'] ?? null;
        $record = BillingInvoice::updateOrCreate(['stripe_invoice_id' => $id], [
            'provider' => 'stripe', 'provider_invoice_id' => $id, 'user_id' => $subscription->user_id, 'billing_subscription_id' => $subscription->id,
            'amount_paid' => $invoice['amount_paid'], 'currency' => $invoice['currency'], 'status' => $invoice['status'],
            'paid_at' => is_int($paidAt) ? CarbonImmutable::createFromTimestamp($paidAt) : null, 'hosted_invoice_url' => $url,
        ]);
        app(PaymentReceipts::class)->record($record);
    }
}
