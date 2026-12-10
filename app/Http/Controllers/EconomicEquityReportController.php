<?php

namespace App\Http\Controllers;

use App\Http\Requests\EconomicEquityReportRequest;
use App\Services\EconomicEquityReports;
use Illuminate\Http\JsonResponse;

class EconomicEquityReportController extends Controller
{
    public function show(EconomicEquityReportRequest $request, EconomicEquityReports $reports): JsonResponse
    {
        return response()->json($reports->show($request->user()->id, $request->filters()))->header('Cache-Control', 'no-store, private');
    }
}
