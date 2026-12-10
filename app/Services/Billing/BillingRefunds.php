<?php

namespace App\Services\Billing;

use App\Models\AuditEntry;
use App\Models\BillingCheckout;
use App\Models\BillingInvoice;
use App\Models\BillingRefund;
use App\Models\BillingRenewal;
use App\Models\BillingSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class BillingRefunds
{
    public function __construct(private StripeClient $stripe, private PayPalClient $paypal, private AxerveClient $axerve) {}

    public function create(User $administrator, int $invoiceId, int $amount, string $reason, string $requestKey): BillingRefund
    {
        $lock = Cache::lock('billing:refund:'.$invoiceId, 120);
        abort_unless($lock->get(), 409, 'Un rimborso è già in lavorazione per questo pagamento.');
        try {
            [$refund,$send] = DB::transaction(function () use ($administrator, $invoiceId, $amount, $reason, $requestKey): array {
                $invoice = BillingInvoice::findOrFail($invoiceId);
                User::whereIn('id', [$invoice->user_id, $administrator->id])->orderBy('id')->lockForUpdate()->get();
                abort_unless(User::findOrFail($administrator->id)->is_admin, 403);
                $invoice = BillingInvoice::whereKey($invoiceId)->lockForUpdate()->firstOrFail();
                $existing = BillingRefund::where('administrator_id', $administrator->id)->where('request_key', $requestKey)->first();
                if ($existing) {
                    abort_unless($existing->billing_invoice_id === $invoiceId && $existing->amount_cents === $amount && $existing->reason === $reason, 409, 'Chiave di rimborso già utilizzata con dati differenti.');

                    return [$existing, false];
                }
                abort_unless($amount >= 1 && $amount <= 100000000 && $invoice->status === 'paid' && $invoice->paid_at && $invoice->amount_paid > 0
                    && in_array($invoice->currency, ['eur', 'usd', 'gbp'], true) && in_array($invoice->provider, ['stripe', 'paypal', 'bancasella'], true), 422, 'Il pagamento non è rimborsabile.');
                $subscription = BillingSubscription::where('user_id', $invoice->user_id)->where('provider', $invoice->provider)->findOrFail($invoice->billing_subscription_id);
                $reserved = (int) BillingRefund::where('billing_invoice_id', $invoiceId)->whereNotIn('status', ['failed'])->sum('amount_cents');
                abort_unless($amount <= $invoice->amount_paid - $reserved, 409, 'L’importo supera il residuo non rimborsato o già riservato.');
                abort_if(BillingRefund::where('billing_invoice_id', $invoiceId)->whereIn('status', ['submitting', 'pending', 'unknown'])->exists(), 409, 'Prima riconciliare il rimborso ancora in attesa.');
                $proof = ['invoice_ref' => $invoice->provider_invoice_id, 'original_amount' => $invoice->amount_paid,
                    'subscription_id' => $subscription->id, 'subscription_ref' => $subscription->provider_subscription_id ?? $subscription->stripe_subscription_id,
                    'customer_ref' => $subscription->provider_customer_id ?? $subscription->stripe_customer_id];
                abort_unless(is_string($proof['invoice_ref']) && is_string($proof['subscription_ref']), 422, 'Origine del pagamento non verificabile.');
                $refund = BillingRefund::create(['user_id' => $invoice->user_id, 'administrator_id' => $administrator->id, 'billing_invoice_id' => $invoiceId,
                    'request_key' => $requestKey, 'refund_key' => (string) Str::uuid(), 'provider' => $invoice->provider, 'status' => 'submitting',
                    'amount_cents' => $amount, 'currency' => $invoice->currency, 'reason' => $reason, 'provider_proof' => $proof]);
                AuditEntry::create(['user_id' => $administrator->id, 'action' => 'billing.refund_requested', 'context' => ['refund_id' => $refund->id, 'invoice_id' => $invoiceId, 'customer_id' => $invoice->user_id, 'amount_cents' => $amount]]);

                return [$refund, true];
            }, 3);
            if (! $send) {
                return $refund;
            }
            $sent = false;
            try {
                $proof = $this->paymentProof($refund);
                DB::transaction(function () use ($refund, $proof, $administrator): void {
                    $this->fence($refund);
                    abort_unless(User::findOrFail($administrator->id)->is_admin, 403);
                    $refund->refresh()->update(['provider_payment_id' => $proof['payment_id'], 'provider_refunded_before' => $proof['refunded'],
                        'provider_proof' => [...$refund->provider_proof, ...$proof], 'submitted_at' => now()]);
                }, 3);
                $sent = true;
                $response = match ($refund->provider) {
                    'stripe' => $this->stripe->request('POST', '/refunds', ['charge' => $refund->provider_payment_id, 'amount' => $refund->amount_cents,
                        'reason' => 'requested_by_customer', 'metadata' => ['duplikat_refund' => $refund->refund_key]], $refund->refund_key),
                    'paypal' => $this->paypal->request('POST', '/v1/payments/sale/'.$refund->provider_payment_id.'/refund',
                        ['amount' => ['total' => $this->amount($refund->amount_cents), 'currency' => strtoupper($refund->currency)], 'invoice_number' => $refund->refund_key], $refund->refund_key),
                    'bancasella' => $this->axerve->request('POST', '/payment/refund', ['shopLogin' => config('axerve.shop_login'), 'paymentID' => $refund->provider_payment_id,
                        'amount' => $this->amount($refund->amount_cents), 'currency' => strtoupper($refund->currency)]),
                };
                if ($refund->provider === 'bancasella') {
                    abort_unless(($response['paymentID'] ?? null) === $refund->provider_payment_id && ($response['transactionType'] ?? null) === 'refund' && ($response['transactionResult'] ?? null) === 'OK', 502);

                    return $this->reconcile($refund);
                }

                return $this->finish($refund, $response);
            } catch (Throwable $exception) {
                $refund = $this->state($refund, $sent ? 'unknown' : 'failed', $sent ? 'refund_outcome_unknown' : 'refund_payment_unverified');
                if (! $sent) {
                    throw $exception;
                }

                return $refund;
            }
        } finally {
            $lock->release();
        }
    }

    public function refresh(User $administrator, int $refundId): BillingRefund
    {
        abort_unless($administrator->fresh()?->is_admin, 403);
        $refund = BillingRefund::findOrFail($refundId);
        $lock = Cache::lock('billing:refund:'.$refund->billing_invoice_id, 120);
        abort_unless($lock->get(), 409, 'Rimborso già in verifica.');
        try {
            if (in_array($refund->status, ['succeeded', 'failed'], true)) {
                return $refund;
            }
            DB::transaction(fn () => $this->fence($refund), 3);
            if ($refund->submitted_at === null) {
                return $this->state($refund, 'failed', 'refund_not_submitted');
            }
            try {
                return $this->reconcile($refund);
            } catch (Throwable) {
                return $this->state($refund, 'unknown', 'refund_reconciliation_required');
            }
        } finally {
            $lock->release();
        }
    }

    private function paymentProof(BillingRefund $refund): array
    {
        $proof = $refund->provider_proof;
        $id = $proof['invoice_ref'];
        if ($refund->provider === 'stripe') {
            $invoice = $this->stripe->request('GET', '/invoices/'.$this->stripe->identifier($id, 'in'));
            $subscription = $invoice['parent']['subscription_details']['subscription'] ?? $invoice['subscription'] ?? null;
            abort_unless(($invoice['id'] ?? null) === $id && ($invoice['customer'] ?? null) === $proof['customer_ref'] && $subscription === $proof['subscription_ref']
                && ($invoice['status'] ?? null) === 'paid' && ($invoice['amount_paid'] ?? null) === $proof['original_amount'] && ($invoice['currency'] ?? null) === $refund->currency, 422, 'Fattura Stripe non corrispondente.');
            $payments = $invoice['payments'] ?? null;
            $intent = $invoice['payment_intent'] ?? null;
            if (is_array($payments)) {
                $data = $payments['data'] ?? [];
                abort_unless(($payments['has_more'] ?? true) === false && is_array($data) && count($data) === 1
                    && ($data[0]['status'] ?? null) === 'paid' && ($data[0]['amount_paid'] ?? null) === $proof['original_amount']
                    && ($data[0]['payment']['type'] ?? null) === 'payment_intent', 422, 'Pagamento Stripe suddiviso o incompleto.');
                $intent = $data[0]['payment']['payment_intent'] ?? null;
            }
            $intent = $this->stripe->identifier($intent, 'pi');
            $payment = $this->stripe->request('GET', '/payment_intents/'.$intent);
            abort_unless(($payment['id'] ?? null) === $intent && ($payment['customer'] ?? null) === $proof['customer_ref'] && ($payment['currency'] ?? null) === $refund->currency
                && ($payment['status'] ?? null) === 'succeeded' && ($payment['amount_received'] ?? null) === $proof['original_amount'], 422, 'Pagamento Stripe non verificato.');
            $chargeId = $this->stripe->identifier($payment['latest_charge'] ?? null, 'ch');
            $charge = $this->stripe->request('GET', '/charges/'.$chargeId);
            abort_unless(($charge['id'] ?? null) === $chargeId && ($charge['customer'] ?? null) === $proof['customer_ref'] && ($charge['payment_intent'] ?? null) === $intent
                && ($charge['currency'] ?? null) === $refund->currency && ($charge['paid'] ?? null) === true && ($charge['captured'] ?? null) === true
                && ($charge['amount_captured'] ?? null) === $proof['original_amount'] && is_int($charge['amount_refunded'] ?? null)
                && $charge['amount_refunded'] >= 0 && $refund->amount_cents <= $proof['original_amount'] - $charge['amount_refunded'], 422, 'Acquisizione Stripe non rimborsabile.');

            return ['payment_id' => $chargeId, 'refunded' => $charge['amount_refunded']];
        }
        if ($refund->provider === 'paypal') {
            $id = $this->reference($id);
            $sale = $this->paypal->request('GET', '/v1/payments/sale/'.$id);
            abort_unless(($sale['id'] ?? null) === $id && ($sale['billing_agreement_id'] ?? null) === $proof['subscription_ref']
                && in_array($sale['state'] ?? null, ['completed', 'partially_refunded'], true) && ($sale['amount']['currency'] ?? null) === strtoupper($refund->currency)
                && $this->paypal->minorUnits($sale['amount']['total'] ?? null) === $proof['original_amount'], 422, 'Pagamento PayPal non corrispondente.');

            return ['payment_id' => $id, 'refunded' => 0];
        }
        $id = $this->axerve->paymentId($id);
        $order = BillingCheckout::where('user_id', $refund->user_id)->where('provider', 'bancasella')->where('provider_session_id', $id)->value('checkout_key');
        if ($order === null) {
            $order = BillingRenewal::where('user_id', $refund->user_id)->where('billing_subscription_id', $proof['subscription_id'])->where('provider_payment_id', $id)->value('request_key');
        }
        abort_unless(is_string($order), 422, 'Ordine Axerve non verificabile.');
        $detail = $this->axerve->request('GET', '/payment/detail/'.$id);
        $events = $this->axerveEvents($refund, $detail, $id, $order);
        abort_unless($events['captured'] === $proof['original_amount'] && $refund->amount_cents <= $events['captured'] - $events['refunded'], 422, 'Importo Axerve non rimborsabile.');

        return ['payment_id' => $id, 'refunded' => $events['refunded'], 'order_ref' => $order, 'refund_events' => $events['refund_events']];
    }

    private function reconcile(BillingRefund $refund): BillingRefund
    {
        if ($refund->provider === 'bancasella') {
            $detail = $this->axerve->request('GET', '/payment/detail/'.$refund->provider_payment_id);
            $events = $this->axerveEvents($refund, $detail, $refund->provider_payment_id, $refund->provider_proof['order_ref']);
            $difference = $events['refunded'] - $refund->provider_refunded_before;
            if ($difference === 0) {
                return $this->state($refund, 'pending', null);
            }
            $new = array_diff_key($events['refund_events'], $refund->provider_proof['refund_events'] ?? []);
            if ($difference !== $refund->amount_cents || count($new) !== 1 || array_values($new)[0] !== $refund->amount_cents) {
                return $this->state($refund, 'unknown', 'refund_provider_proof_ambiguous');
            }

            return $this->state($refund, 'succeeded', null, 'axerve:'.$refund->provider_payment_id.':'.array_key_first($new));
        }
        if (! $refund->provider_refund_id) {
            if ($refund->provider === 'stripe' && $refund->provider_payment_id) {
                $listed = $this->stripe->request('GET', '/refunds', ['charge' => $refund->provider_payment_id, 'limit' => 100]);
                $rows = $listed['data'] ?? null;
                if (is_array($rows) && array_is_list($rows) && count($rows) <= 100 && ($listed['has_more'] ?? true) === false) {
                    $matches = array_values(array_filter($rows, fn ($row) => is_array($row) && ($row['metadata']['duplikat_refund'] ?? null) === $refund->refund_key));
                    if (count($matches) === 1) {
                        return $this->finish($refund, $matches[0]);
                    }
                }
            }

            return $this->state($refund, 'unknown', 'refund_reference_unavailable');
        }
        $response = $refund->provider === 'stripe' ? $this->stripe->request('GET', '/refunds/'.$this->stripe->identifier($refund->provider_refund_id, 're'))
            : $this->paypal->request('GET', '/v1/payments/refund/'.$this->reference($refund->provider_refund_id));

        return $this->finish($refund, $response);
    }

    private function finish(BillingRefund $refund, array $remote): BillingRefund
    {
        $stripe = $refund->provider === 'stripe';
        $id = $stripe ? $this->stripe->identifier($remote['id'] ?? null, 're') : $this->reference($remote['id'] ?? null);
        abort_unless(($refund->provider_refund_id === null || $refund->provider_refund_id === $id)
            && ($stripe ? ($remote['metadata']['duplikat_refund'] ?? null) === $refund->refund_key : ($remote['invoice_number'] ?? null) === $refund->refund_key)
            && ($stripe ? ($remote['charge'] ?? null) === $refund->provider_payment_id : ($remote['sale_id'] ?? null) === $refund->provider_payment_id)
            && ($stripe ? ($remote['currency'] ?? null) === $refund->currency : ($remote['amount']['currency'] ?? null) === strtoupper($refund->currency))
            && ($stripe ? ($remote['amount'] ?? null) === $refund->amount_cents : $this->paypal->minorUnits($remote['amount']['total'] ?? null) === $refund->amount_cents), 502, 'Prova di rimborso non corrispondente.');
        $status = $stripe ? match ($remote['status'] ?? null) {
            'succeeded' => 'succeeded','pending','requires_action' => 'pending','failed','canceled' => 'failed',default => 'unknown'
        }
        : match ($remote['state'] ?? null) {
            'completed' => 'succeeded','pending' => 'pending','failed','cancelled' => 'failed',default => 'unknown'
        };

        return $this->state($refund, $status, $status === 'unknown' ? 'refund_provider_state_unknown' : null, $id);
    }

    private function axerveEvents(BillingRefund $refund, array $detail, string $id, string $order): array
    {
        abort_unless(($detail['paymentID'] ?? null) === $id && ($detail['shopTransactionID'] ?? null) === $order
            && ($detail['currency'] ?? null) === strtoupper($refund->currency) && ($detail['transactionResult'] ?? null) === 'APPROVED'
            && in_array($detail['transactionState'] ?? null, ['MOV', 'STO'], true) && (string) ($detail['transactionErrorCode'] ?? '') === '0'
            && (! isset($detail['shopLogin']) || $detail['shopLogin'] === config('axerve.shop_login')), 422, 'Pagamento Axerve non corrispondente.');
        $events = $detail['events'] ?? null;
        abort_unless(is_array($events) && array_is_list($events) && count($events) <= 500, 422, 'Storico Axerve incompleto.');
        $captured = $refunded = 0;
        $refundEvents = [];
        foreach ($events as $entry) {
            $event = $entry['event'] ?? [];
            if (! in_array($event['eventtype'] ?? null, ['MOV', 'STO'], true)) {
                continue;
            }
            foreach (['eventerrorcode', 'eventErrorCode', 'errorCode'] as $field) {
                abort_if(isset($event[$field]) && (string) $event[$field] !== '0', 422, 'Evento Axerve non confermato.');
            }
            $amount = $this->axerve->minorUnits($event['eventamount'] ?? null);
            if ($event['eventtype'] === 'MOV') {
                $captured += $amount;

                continue;
            }
            $eventId = $this->reference($event['eventID'] ?? null);
            abort_if(isset($refundEvents[$eventId]), 422, 'Evento Axerve duplicato.');
            $refundEvents[$eventId] = $amount;
            $refunded += $amount;
        }
        abort_unless($refunded <= $captured, 422, 'Storico rimborsi Axerve incoerente.');

        return ['captured' => $captured, 'refunded' => $refunded, 'refund_events' => $refundEvents];
    }

    private function state(BillingRefund $refund, string $status, ?string $error, ?string $providerId = null): BillingRefund
    {
        return DB::transaction(function () use ($refund, $status, $error, $providerId): BillingRefund {
            $this->fence($refund);
            $current = BillingRefund::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if (in_array($current->status, ['succeeded', 'failed'], true)) {
                return $current;
            }
            $changed = $current->status !== $status;
            $current->update(['status' => $status, 'error_code' => $error, 'provider_refund_id' => $providerId ?? $current->provider_refund_id, 'confirmed_at' => $status === 'succeeded' ? now() : null]);
            if ($changed) {
                AuditEntry::create(['user_id' => $current->administrator_id, 'action' => 'billing.refund_'.$status, 'context' => ['refund_id' => $current->id, 'invoice_id' => $current->billing_invoice_id, 'customer_id' => $current->user_id]]);
            }

            return $current;
        }, 3);
    }

    private function fence(BillingRefund $refund): void
    {
        User::whereIn('id', [$refund->user_id, $refund->administrator_id])->orderBy('id')->lockForUpdate()->get();
        $invoice = BillingInvoice::where('user_id', $refund->user_id)->where('provider', $refund->provider)->whereKey($refund->billing_invoice_id)->lockForUpdate()->firstOrFail();
        $proof = $refund->provider_proof;
        $subscription = BillingSubscription::where('user_id', $refund->user_id)->where('provider', $refund->provider)->findOrFail($proof['subscription_id']);
        abort_unless($invoice->provider_invoice_id === $proof['invoice_ref'] && $invoice->currency === $refund->currency
            && $invoice->billing_subscription_id === $proof['subscription_id']
            && ($subscription->provider_subscription_id ?? $subscription->stripe_subscription_id) === $proof['subscription_ref'],409,'Origine del pagamento modificata.');
    }

    private function reference(mixed $value): string
    {
        abort_unless(is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$value) === 1,502,'Riferimento del provider non valido.');

        return $value;
    }

    private function amount(int $cents): string
    {
        return intdiv($cents,100).'.'.str_pad((string) ($cents % 100),2,'0',STR_PAD_LEFT);
    }
}
