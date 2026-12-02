<?php

namespace App\Http\Middleware;

use App\Models\TerminalLink;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateTerminal
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        abort_unless(preg_match('/^dt_[a-f0-9]{64}$/D', $token), 401, 'Credenziale terminale non valida.');
        $link = TerminalLink::where('token_hash', hash('sha256', $token))->where('status', '!=', 'revoked')->first();
        abort_unless($link, 401, 'Credenziale terminale non valida.');
        abort_if(strlen($request->getContent()) > 524288, 413, 'Snapshot troppo grande.');
        $request->attributes->set('terminal_link', $link);

        return $next($request);
    }
}
