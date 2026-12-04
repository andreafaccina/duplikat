<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureEmailVerifiedForSetup
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->hasVerifiedEmail()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Conferma il tuo indirizzo email dalla pagina Sicurezza prima di questa operazione.', 'code' => 'email_unverified'], 403)->header('Cache-Control', 'no-store');
            }

            return redirect('/?security=verify');
        }

        return $next($request);
    }
}
