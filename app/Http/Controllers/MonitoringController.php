<?php

namespace App\Http\Controllers;

use App\Services\MonitoringSnapshot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MonitoringController extends Controller
{
    public function index(Request $request, MonitoringSnapshot $snapshot): JsonResponse
    {
        return response()->json($snapshot->forUser($request->user()->id))->header('Cache-Control', 'no-store');
    }
}
