<?php

namespace App\Http\Controllers;

use App\Models\BillingInvoice;
use App\Models\BillingRefund;
use App\Models\User;
use App\Services\Billing\BillingRefunds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BillingRefundController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);
        $data = $request->validate(['user_id' => ['required', 'integer', 'min:1']]);
        User::findOrFail($data['user_id']);
        $invoices = BillingInvoice::where('user_id', $data['user_id'])->latest('id')->limit(50)->get();
        $totals = BillingRefund::where('user_id', $data['user_id'])->whereIn('billing_invoice_id', $invoices->modelKeys())->select('billing_invoice_id')
            ->selectRaw("SUM(CASE WHEN status = 'succeeded' THEN amount_cents ELSE 0 END) AS refunded")
            ->selectRaw("SUM(CASE WHEN status IN ('submitting', 'pending', 'unknown') THEN amount_cents ELSE 0 END) AS reserved")
            ->groupBy('billing_invoice_id')->get()->keyBy('billing_invoice_id');
        $rows = $invoices->map(function (BillingInvoice $invoice) use ($totals): array {
            $total = $totals->get($invoice->id);

            return [...$invoice->only(['id', 'user_id', 'provider', 'provider_invoice_id', 'amount_paid', 'currency', 'status', 'paid_at']),
                'refunded_cents' => (int) ($total?->refunded ?? 0), 'reserved_refund_cents' => (int) ($total?->reserved ?? 0)];
        });

        return response()->json(['invoices' => $rows, 'refunds' => BillingRefund::where('user_id', $data['user_id'])->latest('id')->limit(50)->get()->map($this->dto(...))])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, int $id, BillingRefunds $refunds): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);
        if (is_string($request->input('reason'))) {
            $request->merge(['reason' => trim($request->input('reason'))]);
        }
        $data = $request->validate(['idempotency_key' => ['required', 'uuid'], 'amount_cents' => ['required', 'integer', 'min:1', 'max:100000000'],
            'reason' => ['required', 'string', 'min:3', 'max:300']]);
        abort_unless(is_int($data['amount_cents']), 422, 'L’importo deve essere un intero JSON in centesimi.');
        $refund = $refunds->create($request->user(), $id, $data['amount_cents'], $data['reason'], strtolower($data['idempotency_key']));

        return response()->json($this->dto($refund), 202)->header('Cache-Control', 'no-store, private');
    }

    public function refresh(Request $request, int $id, BillingRefunds $refunds): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        return response()->json($this->dto($refunds->refresh($request->user(), $id)))->header('Cache-Control', 'no-store, private');
    }

    private function dto(BillingRefund $refund): array
    {
        return $refund->only(['id', 'user_id', 'billing_invoice_id', 'provider', 'status', 'amount_cents', 'currency', 'reason', 'request_key',
            'refund_key', 'provider_refund_id', 'submitted_at', 'confirmed_at', 'error_code', 'created_at']);
    }
}
