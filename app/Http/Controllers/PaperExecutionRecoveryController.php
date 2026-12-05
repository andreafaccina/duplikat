<?php

namespace App\Http\Controllers;

use App\Services\PaperExecutionRecovery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaperExecutionRecoveryController extends Controller
{
    public function retry(Request $request, int $id, PaperExecutionRecovery $recovery): JsonResponse
    {
        $data = $request->validate(['generation' => 'required|integer|min:1|max:4294967294']);
        $result = $recovery->retry($request->user()->id, $id, (int) $data['generation']);

        return response()->json(['execution' => $result['execution']->only(['id', 'status', 'reason', 'dispatch_generation']),
            'replayed' => $result['replayed']], $result['replayed'] ? 200 : 202)->header('Cache-Control', 'no-store, private');
    }
}
