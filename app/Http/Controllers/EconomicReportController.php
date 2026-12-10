<?php

namespace App\Http\Controllers;

use App\Http\Requests\EconomicReportRequest;
use App\Services\EconomicReports;
use App\Services\ExecutionReports;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EconomicReportController extends Controller
{
    public function summary(EconomicReportRequest $request, EconomicReports $reports): JsonResponse
    {
        return response()->json($reports->summary($request->user()->id, $request->filters()))->header('Cache-Control', 'no-store, private');
    }

    public function deals(EconomicReportRequest $request, EconomicReports $reports): JsonResponse
    {
        return response()->json($reports->page($request->user()->id, $request->filters(), $request->reportCursor()))->header('Cache-Control', 'no-store, private');
    }

    public function export(EconomicReportRequest $request, EconomicReports $reports): StreamedResponse
    {
        $filters = $request->filters();
        $rows = $reports->export($request->user()->id, $filters);

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, EconomicReports::COLUMNS, ',', '"', '', "\r\n");
            foreach ($rows as $row) {
                fputcsv($output, array_map(fn (mixed $value): int|string => ExecutionReports::csvCell(is_bool($value) ? (int) $value : $value), array_values($row)), ',', '"', '', "\r\n");
            }
            fclose($output);
        }, 'duplikat-economic-report-'.$filters['date_from'].'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }
}
