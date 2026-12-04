<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EmailVerificationController extends Controller
{
    public function verify(Request $request, int $id, string $hash): Response
    {
        if (! $request->user()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Accedi per confermare il tuo indirizzo email.'], 401)->header('Cache-Control', 'no-store');
            }

            return redirect('/?'.http_build_query(['verify_email' => $request->getRequestUri()], '', '&', PHP_QUERY_RFC3986));
        }
        abort_unless($request->user()->id === $id, 403, 'Accedi con l’account destinatario di questa email.');
        $user = DB::transaction(function () use ($id, $hash): User {
            $user = User::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless(hash_equals(sha1($user->getEmailForVerification()), $hash), 403, 'L’indirizzo email non corrisponde al link.');
            if (! $user->hasVerifiedEmail()) {
                $user->markEmailAsVerified();
                AuditEntry::create(['user_id' => $user->id, 'action' => 'security.email_verified', 'context' => []]);
                event(new Verified($user));
            }

            return $user;
        }, 3);
        Auth::setUser($user);

        return $request->expectsJson() ? response()->json(['verified' => true])->header('Cache-Control', 'no-store') : redirect('/?email_verified=1');
    }

    public function resend(Request $request): JsonResponse
    {
        DB::transaction(function () use ($request): void {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            if (! $user->hasVerifiedEmail()) {
                $user->sendEmailVerificationNotification();
            }
        }, 3);

        return response()->json(['message' => 'Se l’indirizzo deve ancora essere confermato, la nuova email è stata accodata.'], 202)->header('Cache-Control', 'no-store');
    }
}
