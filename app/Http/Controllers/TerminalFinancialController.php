<?php

namespace App\Http\Controllers;

use App\Http\Requests\TerminalFinancialPageRequest;
use App\Http\Requests\TerminalFinancialPlanRequest;
use App\Services\TerminalFinancialHistory;
use Symfony\Component\HttpFoundation\Response;

class TerminalFinancialController extends Controller
{
    public function plan(TerminalFinancialPlanRequest $request, TerminalFinancialHistory $history): Response
    {
        return response($history->plan($request->attributes->get('terminal_link'), $request->validated()), 200,
            ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'private, no-store']);
    }

    public function page(TerminalFinancialPageRequest $request, TerminalFinancialHistory $history): Response
    {
        $result = $history->page($request->attributes->get('terminal_link'), $request->validated());

        return response($result, str_starts_with($result, 'REJECT|') ? 422 : 200,
            ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'private, no-store']);
    }
}
