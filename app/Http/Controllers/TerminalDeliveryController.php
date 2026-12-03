<?php

namespace App\Http\Controllers;

use App\Http\Requests\TerminalSessionRequest;
use App\Models\TerminalLink;
use App\Models\User;
use App\Trading\Terminal\TerminalCoordinator;
use App\Trading\Terminal\TerminalDelivery;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class TerminalDeliveryController extends Controller
{
    public function session(TerminalSessionRequest $request, TerminalDelivery $delivery): Response
    {
        return DB::transaction(function () use ($request, $delivery): Response {
            $link = $this->authenticatedSession($request);

            return response('', 200, $delivery->headers($link));
        }, 3);
    }

    public function claim(TerminalSessionRequest $request, TerminalCoordinator $coordinator, TerminalDelivery $delivery): Response
    {
        return DB::transaction(function () use ($request, $coordinator, $delivery): Response {
            $link = $this->authenticatedSession($request);
            $coordinator->reconcile($link->user_id);
            $line = $delivery->claim($link);

            return response($line ?? '', $line === null ? 204 : 200, $delivery->headers($link));
        }, 3);
    }

    private function authenticatedSession(TerminalSessionRequest $request): TerminalLink
    {
        $authenticated = $request->attributes->get('terminal_link');
        User::whereKey($authenticated->user_id)->lockForUpdate()->firstOrFail();
        $link = TerminalLink::whereKey($authenticated->id)->lockForUpdate()->firstOrFail();
        abort_unless($link->status !== 'revoked' && hash_equals($link->token_hash, $authenticated->token_hash), 401, 'Credenziale terminale revocata.');
        abort_unless($link->session_id && hash_equals($link->session_id, $request->validated('session_id')) && $link->lease_expires_at?->isFuture(), 409, 'Sessione terminale assente, scaduta o differente.');

        return $link;
    }
}
