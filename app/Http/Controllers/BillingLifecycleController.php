<?php

namespace App\Http\Controllers;

use App\Services\Billing\PlanChanges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BillingLifecycleController extends Controller
{
    public function quote(Request $request, PlanChanges $changes): JsonResponse
    {
        $data = $request->validate(['plan_id' => ['required', 'integer', 'min:1']]);

        return response()->json(['change' => $changes->describe($changes->quote($request->user()->id, (int) $data['plan_id']))])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, PlanChanges $changes): JsonResponse
    {
        $data = $request->validate(['plan_id' => ['required', 'integer', 'min:1'], 'quote_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'uuid'], 'consent_amount_cents' => ['required', 'integer', 'min:0', 'max:100000000'], 'consent_currency' => ['required', 'in:eur,usd,gbp']]);

        return response()->json(['change' => $changes->describe($changes->store($request->user()->id, (int) $data['quote_id'], (int) $data['plan_id'],
            $data['idempotency_key'], (int) $data['consent_amount_cents'], $data['consent_currency']))])->header('Cache-Control', 'no-store');
    }

    public function refresh(Request $request, int $id, PlanChanges $changes): JsonResponse
    {
        return response()->json(['change' => $changes->describe($changes->refresh($request->user()->id, $id))])->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, int $id, PlanChanges $changes): JsonResponse
    {
        return response()->json(['change' => $changes->describe($changes->destroy($request->user()->id, $id))])->header('Cache-Control', 'no-store');
    }
}
