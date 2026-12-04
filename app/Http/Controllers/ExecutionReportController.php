<?php

namespace App\Http\Controllers;

use App\Http\Requests\ExecutionReportRequest;
use App\Services\ExecutionReports;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExecutionReportController extends Controller
{
    public function index(ExecutionReportRequest $request, ExecutionReports $reports): JsonResponse
    {
        return response()->json($reports->page($request->user()->id, $request->filters(), $request->reportCursor()))
            ->header('Cache-Control', 'no-store, private');
    }

    public function export(ExecutionReportRequest $request, ExecutionReports $reports): StreamedResponse
    {
        $filters = $request->filters();
        $rows = $reports->export($request->user()->id, $filters);
        $filename = 'duplikat-'.$filters['source'].'-'.$filters['date_from'].'-'.$filters['date_to'].'.csv';

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ExecutionReports::Columns, ',', '"', '', "\r\n");
            foreach ($rows as $row) {
                fputcsv($output, array_map(ExecutionReports::csvCell(...), array_values($row)), ',', '"', '', "\r\n");
            }
            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer']);
    }
}
