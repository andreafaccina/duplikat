<?php

namespace App\Services\Billing;

use App\Jobs\DeliverBillingReceipt;
use App\Models\BillingInvoice;
use App\Models\BillingReceipt;
use Illuminate\Support\Facades\DB;
use LogicException;

class PaymentReceipts
{
    /** The verified payment and its notification outbox are committed together. */
    public function record(BillingInvoice $invoice): ?BillingReceipt
    {
        if ($invoice->status !== 'paid' || $invoice->paid_at === null || ! $invoice->provider_invoice_id) {
            return null;
        }
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Payment receipt creation requires the payment owner transaction.');
        }
        $receipt = BillingReceipt::firstOrCreate(['billing_invoice_id' => $invoice->id], [
            'user_id' => $invoice->user_id, 'provider' => $invoice->provider, 'provider_reference' => $invoice->provider_invoice_id,
            'amount_cents' => $invoice->amount_paid, 'currency' => $invoice->currency, 'paid_at' => $invoice->paid_at, 'delivery_status' => 'queued']);
        abort_unless($receipt->user_id === $invoice->user_id && $receipt->provider === $invoice->provider
            && $receipt->provider_reference === $invoice->provider_invoice_id && $receipt->amount_cents === $invoice->amount_paid
            && $receipt->currency === $invoice->currency, 409, 'Il pagamento registrato differisce dalla ricevuta originale.');
        if ($receipt->wasRecentlyCreated) {
            DeliverBillingReceipt::dispatch($receipt->id)->onConnection('database')->onQueue('notifications')->beforeCommit();
        }

        return $receipt;
    }
}
