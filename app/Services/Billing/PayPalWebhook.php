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
use Throwable;

class PayPalWebhook
{
    private const EVENTS = ['PAYMENT.SALE.COMPLETED', 'BILLING.SUBSCRIPTION.CREATED', 'BILLING.SUBSCRIPTION.ACTIVATED',
        'BILLING.SUBSCRIPTION.UPDATED', 'BILLING.SUBSCRIPTION.CANCELLED', 'BILLING.SUBSCRIPTION.SUSPENDED',
        'BILLING.SUBSCRIPTION.EXPIRED', 'BILLING.SUBSCRIPTION.PAYMENT.FAILED'];

    public function __construct(private PayPalClient $paypal) {}

    /** @param array<string, ?string> $headers */
    public function handle(#[\SensitiveParameter] string $body, #[\SensitiveParameter] array $headers): void
    {
        $event = $this->verify($body, $headers);
        $created = $this->date($event['create_time'])->getTimestamp();
        $receipt = BillingWebhookEvent::firstOrCreate(['provider' => 'paypal', 'provider_event_id' => $event['id']], [
            'type' => $event['event_type'], 'payload_hash' => hash('sha256', $body), 'status' => 'received', 'stripe_created' => $created,
        ]);
        abort_unless(hash_equals($receipt->payload_hash, hash('sha256', $body)), 409, 'Evento PayPal già ricevuto con contenuto differente.');
        if ($receipt->status === 'processed') {
            return;
        }
        if (! in_array($event['event_type'], self::EVENTS, true)) {
            $receipt->update(['status' => 'processed']);

            return;
        }
        $resource = $event['resource'];
        $isPayment = $event['event_type'] === 'PAYMENT.SALE.COMPLETED';
        $id = $this->paypal->identifier($isPayment ? ($resource['billing_agreement_id'] ?? null) : ($resource['id'] ?? null));
        $existing = BillingSubscription::where('provider', 'paypal')->where('provider_subscription_id', $id)->first();
        $checkout = BillingCheckout::where('provider', 'paypal')->where('provider_subscription_id', $id)->first();
        if (! $existing && ! $checkout) {
            $bootstrap = $this->canonical($id);
            $key = $bootstrap['custom_id'] ?? null;
            $checkout = is_string($key) ? BillingCheckout::where('provider', 'paypal')->where('checkout_key', $key)->first() : null;
        }
        if (! $existing && ! $checkout) {
            $receipt->update(['status' => 'processed']);

            return;
        }
        $userId = $existing?->user_id ?? $checkout->user_id;
        $reservation = DB::transaction(function () use ($userId, $receipt, $checkout, $id, $created): ?array {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $receipt->refresh();
            if ($receipt->status === 'processed') {
                return null;
            }
            $subscription = BillingSubscription::where('provider', 'paypal')->where('provider_subscription_id', $id)->first();
            if (! $subscription) {
                abort_unless($checkout && $checkout->user_id === $userId, 422, 'Checkout PayPal di origine non trovato.');
                $checkout->refresh();
                abort_if($checkout->provider_subscription_id && $checkout->provider_subscription_id !== $id, 422, 'Abbonamento PayPal del checkout non corrispondente.');
                abort_if(BillingSubscription::where('user_id', $userId)->whereNotIn('status', ['canceled', 'incomplete_expired'])->exists(), 409, 'Un altro abbonamento è già associato al cliente.');
                $subscription = BillingSubscription::create([
                    'user_id' => $userId, 'billing_plan_id' => $checkout->billing_plan_id, 'provider' => 'paypal', 'provider_subscription_id' => $id,
                    'plan_snapshot' => [...$checkout->plan_snapshot, 'checkout_key' => $checkout->checkout_key], 'status' => 'incomplete', 'sync_version' => 0,
                ]);
            }
            abort_unless($subscription->user_id === $userId, 422, 'Proprietario PayPal non corrispondente.');
            $historyOnly = $subscription->last_event_created !== null && $created < $subscription->last_event_created;
            if (! $historyOnly) {
                $subscription->update(['sync_version' => $subscription->sync_version + 1, 'last_event_created' => $created]);
            }

            return ['id' => $subscription->id, 'user_id' => $userId, 'version' => $subscription->sync_version, 'history_only' => $historyOnly];
        }, 3);
        if ($reservation === null) {
            return;
        }
        $remote = $this->canonical($id);
        $snapshot = BillingSubscription::findOrFail($reservation['id'])->plan_snapshot;
        $this->paypal->assertPlan($this->paypal->request('GET', '/v1/billing/plans/'.$this->paypal->identifier($snapshot['paypal_plan_id'] ?? null, 'P')), $snapshot, false);
        $transactions = $this->transactions($id, $reservation['history_only'] ? $this->date($event['create_time']) : now('UTC')->toImmutable());
        if ($isPayment) {
            $paymentId = $this->transactionId($resource['id'] ?? null);
            abort_unless(collect($transactions)->contains(fn (array $payment): bool => $payment['id'] === $paymentId), 503, 'Pagamento PayPal in attesa di evidenza autorevole.');
        }
        DB::transaction(function () use ($reservation, $remote, $transactions, $receipt, $checkout, $id): void {
            User::whereKey($reservation['user_id'])->lockForUpdate()->firstOrFail();
            $subscription = BillingSubscription::findOrFail($reservation['id']);
            $this->assertSubscription($subscription, $remote, $id);
            foreach ($transactions as $payment) {
                $this->recordPayment($subscription, $payment);
            }
            if ($reservation['history_only'] || $subscription->sync_version !== $reservation['version']) {
                $receipt->update(['status' => 'processed']);

                return;
            }
            $status = $remote['status'];
            $paidUntil = $subscription->paid_until;
            $nextBilling = isset($remote['billing_info']['next_billing_time']) ? $this->date($remote['billing_info']['next_billing_time']) : null;
            foreach ($transactions as $payment) {
                if ($payment['status'] !== 'COMPLETED') {
                    continue;
                }
                $this->assertPayment($subscription, $payment);
                $end = $this->date($payment['time'])->addMonthNoOverflow();
                if ($nextBilling && $nextBilling->lt($end)) {
                    $end = $nextBilling;
                }
                if ($paidUntil === null || $end->gt($paidUntil)) {
                    $paidUntil = $end;
                }
            }
            $localStatus = match ($status) {
                'ACTIVE' => 'active',
                'CANCELLED' => $paidUntil === null ? 'incomplete' : ($paidUntil->isFuture() ? 'active' : 'canceled'),
                'SUSPENDED' => 'past_due',
                'EXPIRED' => 'canceled',
                default => 'incomplete',
            };
            $payer = $remote['subscriber']['payer_id'] ?? null;
            $subscription->update(['provider_status' => $status, 'provider_customer_id' => $payer ?? $subscription->provider_customer_id,
                'status' => $localStatus, 'paid_until' => $paidUntil, 'current_period_end' => $nextBilling ?? $paidUntil, 'cancel_at_period_end' => $status === 'CANCELLED']);
            if ($checkout) {
                $checkout->update(['provider_subscription_id' => $id, 'provider_customer_id' => $payer,
                    'status' => in_array($status, ['APPROVAL_PENDING', 'APPROVED'], true) ? 'open' : 'completed']);
            }
            $receipt->update(['status' => 'processed']);
            AuditEntry::create(['user_id' => $subscription->user_id, 'action' => 'billing.subscription_synchronized',
                'context' => ['subscription_id' => $subscription->id, 'provider' => 'paypal', 'status' => $localStatus, 'event_id' => $receipt->provider_event_id]]);
        }, 3);
    }

    /** @param array<string, ?string> $headers
     * @return array<string, mixed>
     */
    private function verify(string $body, array $headers): array
    {
        abort_unless($this->paypal->configured(), 503, 'PayPal non configurato sul server.');
        abort_if(strlen($body) > 262144, 413, 'Notifica PayPal troppo grande.');
        try {
            $event = json_decode($body, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            abort(400, 'Notifica PayPal non valida.');
        }
        abort_unless(is_array($event) && is_string($event['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,220}$/D', $event['id'])
            && is_string($event['event_type'] ?? null) && strlen($event['event_type']) <= 100 && is_array($event['resource'] ?? null)
            && is_string($event['create_time'] ?? null), 400, 'Notifica PayPal non valida.');
        $this->date($event['create_time']);
        foreach (['auth_algo', 'cert_url', 'transmission_id', 'transmission_sig', 'transmission_time'] as $name) {
            abort_unless(is_string($headers[$name] ?? null) && $headers[$name] !== '' && strlen($headers[$name]) <= 4096, 400, 'Firma PayPal mancante o non valida.');
        }
        $certificate = parse_url($headers['cert_url']);
        abort_unless(is_array($certificate) && ($certificate['scheme'] ?? null) === 'https'
            && in_array($certificate['host'] ?? '', ['api.paypal.com', 'api-m.paypal.com', 'api.sandbox.paypal.com', 'api-m.sandbox.paypal.com'], true)
            && str_starts_with($certificate['path'] ?? '', '/v1/notifications/certs/') && ! isset($certificate['port'])
            && ! isset($certificate['user']) && ! isset($certificate['pass']) && ! isset($certificate['query']), 400, 'Certificato PayPal non valido.');
        $verified = $this->paypal->request('POST', '/v1/notifications/verify-webhook-signature', [...$headers,
            'webhook_id' => config('paypal.webhook_id'), 'webhook_event' => $event]);
        abort_unless(($verified['verification_status'] ?? null) === 'SUCCESS', 400, 'Firma PayPal non valida.');

        return $event;
    }

    /** @return array<string, mixed> */
    private function canonical(string $id): array
    {
        return $this->paypal->request('GET', '/v1/billing/subscriptions/'.$id);
    }

    /** @return list<array<string, mixed>> */
    private function transactions(string $id, CarbonImmutable $around): array
    {
        $end = $around->addDay()->min(now('UTC')->toImmutable());
        $result = $this->paypal->request('GET', '/v1/billing/subscriptions/'.$id.'/transactions', [
            'start_time' => $around->subDays(31)->format('Y-m-d\TH:i:s\Z'), 'end_time' => $end->format('Y-m-d\TH:i:s\Z'),
        ]);
        $transactions = $result['transactions'] ?? null;
        abort_unless(is_array($transactions) && count($transactions) <= 64 && ($result['total_pages'] ?? 1) <= 1
            && ($result['total_items'] ?? count($transactions)) === count($transactions), 503, 'Storico PayPal incompleto: sincronizzazione da verificare.');
        foreach ($result['links'] ?? [] as $link) {
            abort_if(($link['rel'] ?? null) === 'next', 503, 'Storico PayPal richiede ulteriore riconciliazione.');
        }
        foreach ($transactions as $transaction) {
            abort_unless(is_array($transaction), 502, 'Transazione PayPal non valida.');
            $this->transactionId($transaction['id'] ?? null);
            abort_unless(in_array($transaction['status'] ?? null, ['COMPLETED', 'DECLINED', 'PARTIALLY_REFUNDED', 'PENDING', 'REFUNDED', 'FAILED'], true), 502, 'Stato transazione PayPal non valido.');
            abort_if($this->date($transaction['time'] ?? null)->gt(now('UTC')->addMinutes(5)), 502, 'Data pagamento PayPal non valida.');
        }

        return $transactions;
    }

    /** @param array<string, mixed> $remote */
    private function assertSubscription(BillingSubscription $subscription, array $remote, string $id): void
    {
        abort_unless(($remote['id'] ?? null) === $id && ($remote['plan_id'] ?? null) === $subscription->plan_snapshot['paypal_plan_id']
            && ($remote['custom_id'] ?? null) === ($subscription->plan_snapshot['checkout_key'] ?? null)
            && ! ($remote['plan_overridden'] ?? false) && (! isset($remote['quantity']) || (string) $remote['quantity'] === '1')
            && ($subscription->provider_customer_id === null || ($remote['subscriber']['payer_id'] ?? null) === $subscription->provider_customer_id)
            && in_array($remote['status'] ?? null, ['ACTIVE', 'APPROVAL_PENDING', 'APPROVED', 'SUSPENDED', 'CANCELLED', 'EXPIRED'], true), 422, 'Abbonamento PayPal non corrispondente.');
        if (isset($remote['shipping_amount'])) {
            abort_unless($this->paypal->minorUnits($remote['shipping_amount']['value'] ?? null) === 0, 422, 'Supplementi PayPal non supportati.');
        }
    }

    /** @param array<string, mixed> $payment */
    private function assertPayment(BillingSubscription $subscription, array $payment): void
    {
        $amount = $payment['amount_with_breakdown']['gross_amount'] ?? [];
        abort_unless(($amount['currency_code'] ?? null) === strtoupper($subscription->plan_snapshot['currency'])
            && $this->paypal->minorUnits($amount['value'] ?? null) === (int) $subscription->plan_snapshot['monthly_price_cents'], 422, 'Importo pagato PayPal non corrispondente.');
    }

    /** @param array<string, mixed> $payment */
    private function recordPayment(BillingSubscription $subscription, array $payment): void
    {
        if ($payment['status'] === 'COMPLETED') {
            $this->assertPayment($subscription, $payment);
        } else {
            abort_unless(($payment['amount_with_breakdown']['gross_amount']['currency_code'] ?? null) === strtoupper($subscription->plan_snapshot['currency']), 422, 'Valuta PayPal non corrispondente.');
        }
        $id = $this->transactionId($payment['id']);
        $existing = BillingInvoice::where('provider', 'paypal')->where('provider_invoice_id', $id)->first();
        abort_if($existing && ($existing->user_id !== $subscription->user_id || $existing->billing_subscription_id !== $subscription->id), 422, 'Pagamento PayPal appartenente a un altro cliente.');
        $record = BillingInvoice::updateOrCreate(['provider' => 'paypal', 'provider_invoice_id' => $id], [
            'user_id' => $subscription->user_id, 'billing_subscription_id' => $subscription->id,
            'amount_paid' => $payment['status'] === 'COMPLETED' ? $this->paypal->minorUnits($payment['amount_with_breakdown']['gross_amount']['value']) : ($existing?->amount_paid ?? 0),
            'currency' => $subscription->plan_snapshot['currency'], 'status' => match ($payment['status']) {
                'COMPLETED', 'PARTIALLY_REFUNDED' => 'paid', 'PENDING' => 'open', 'REFUNDED' => 'refunded', default => 'failed'
            },
            'paid_at' => $payment['status'] === 'COMPLETED' ? $this->date($payment['time']) : $existing?->paid_at, 'hosted_invoice_url' => null,
        ]);
        app(PaymentReceipts::class)->record($record);
    }

    private function transactionId(mixed $value): string
    {
        abort_unless(is_string($value) && preg_match('/^[A-Za-z0-9_-]{3,60}$/D', $value), 502, 'Identificativo transazione PayPal non valido.');

        return $value;
    }

    private function date(mixed $value): CarbonImmutable
    {
        abort_unless(is_string($value) && strlen($value) <= 64 && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $value), 422, 'Data PayPal non valida.');
        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            abort(422, 'Data PayPal non valida.');
        }
    }
}
