<?php

namespace App\Http\Controllers;

use App\Services\SetupGuide;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SetupGuideController extends Controller
{
    public function index(Request $request, SetupGuide $guide): JsonResponse
    {
        $data = $request->validate(['source' => ['sometimes', 'required', 'string', Rule::in(['paper', 'terminals', 'ctrader'])],
            'environment' => ['sometimes', 'required', 'string', Rule::in(['demo', 'live'])]]);

        return response()->json($guide->forUser($request->user()->id, $data['source'] ?? 'paper', $data['environment'] ?? 'demo'))->header('Cache-Control', 'no-store, private');
    }
}
