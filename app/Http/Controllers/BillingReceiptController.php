<?php

namespace App\Http\Controllers;

use App\Models\BillingReceipt;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class BillingReceiptController extends Controller
{
    public function show(Request $request, int $id): Response
    {
        $receipt = BillingReceipt::where('user_id', $request->user()->id)->findOrFail($id);

        return response()->view('billing-receipt', ['receipt' => $receipt])
            ->header('Cache-Control', 'no-store, private')->header('X-Robots-Tag', 'noindex, nofollow')->header('Referrer-Policy', 'no-referrer');
    }
}
