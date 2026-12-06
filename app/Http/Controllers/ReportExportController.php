<?php

namespace App\Http\Controllers;

use App\Http\Requests\ExecutionReportRequest;
use App\Services\ReportExports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportExportController extends Controller
{
    public function index(Request $request, ReportExports $exports): JsonResponse
    {
        return response()->json($exports->page($request->user()->id))->header('Cache-Control', 'no-store, private');
    }

    public function store(ExecutionReportRequest $request, ReportExports $exports): JsonResponse
    {
        $result = $exports->request($request->user()->id, $request->filters(), $request->validated('idempotency_key'));

        return response()->json($result, $result['replayed'] ? 200 : 202)->header('Cache-Control', 'no-store, private');
    }

    public function cancel(Request $request, int $id, ReportExports $exports): JsonResponse
    {
        return response()->json(['export' => $exports->cancel($request->user()->id, $id)])->header('Cache-Control', 'no-store, private');
    }

    public function download(Request $request, int $id, ReportExports $exports): StreamedResponse
    {
        $file = $exports->download($request->user()->id, $id);

        return response()->streamDownload(function () use ($file): void {
            try {
                fpassthru($file['stream']);
            } finally {
                fclose($file['stream']);
            }
        }, $file['filename'], ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Length' => (string) $file['bytes'],
            'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer']);
    }
}
