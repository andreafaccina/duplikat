<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureSessionCurrent
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user) {
            $version = $request->session()->get('auth.version');
            if ($version === null && $user->auth_version === 0) {
                $request->session()->put('auth.version', 0);
            } elseif (! is_int($version) || $version !== $user->auth_version) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Sessione scaduta per una modifica alla sicurezza. Accedi nuovamente.', 'csrf_token' => csrf_token()], 401)->header('Cache-Control', 'no-store');
            }
        }

        return $next($request);
    }
}
