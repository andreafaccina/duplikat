<?php

namespace App\Http\Controllers;

use App\Services\OperationsSnapshot;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class OperationsController extends Controller
{
    public function ready(OperationsSnapshot $snapshot): JsonResponse
    {
        $result = $snapshot->ready();

        return response()->json($result, $result['status'] === 'ready' ? 200 : 503);
    }

    public function metrics(OperationsSnapshot $snapshot): Response
    {
        try {
            return response($snapshot->metrics(), 200, ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8']);
        } catch (Throwable) {
            return response("# Scrape failed; no partial metrics are published.\n", 503, ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8']);
        }
    }
}
