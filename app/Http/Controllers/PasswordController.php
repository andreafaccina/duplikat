<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Security\TwoFactorAuthentication;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Throwable;

class PasswordController extends Controller
{
    public function forgot(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate(['email' => 'required|email|max:254']);
        try {
            $initial = User::where('email', $data['email'])->first();
            DB::transaction(function () use ($data, $initial): void {
                if ($initial) {
                    User::whereKey($initial->id)->lockForUpdate()->firstOrFail();
                }
                Password::broker()->sendResetLink($data);
            }, 3);
        } catch (Throwable $exception) {
            Log::warning('security.password_reset_delivery_failed', ['exception_type' => $exception::class]);
        }

        return response()->json(['message' => 'Se l’indirizzo è registrato, riceverai le istruzioni per reimpostare la password.'], 202)->header('Cache-Control', 'no-store');
    }

    public function reset(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate(['email' => 'required|email|max:254', 'token' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'password' => ['required', 'confirmed', PasswordRule::min(12)->letters()->numbers()]]);
        $initial = User::where('email', $data['email'])->first();
        $status = DB::transaction(function () use ($data, $initial): string {
            if ($initial) {
                User::whereKey($initial->id)->lockForUpdate()->firstOrFail();
            }

            return Password::broker()->reset($data, function (User $user, #[\SensitiveParameter] string $password): void {
                $this->replacePassword($user, $password);
                AuditEntry::create(['user_id' => $user->id, 'action' => 'security.password_reset', 'context' => ['other_sessions_revoked' => true]]);
                event(new PasswordReset($user));
            });
        }, 3);
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['token' => 'Link non valido o scaduto. Richiedi una nuova email di recupero.']);
        }
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Password aggiornata. Accedi con la nuova password e, se attiva, la verifica a due fattori.', 'csrf_token' => csrf_token()])->header('Cache-Control', 'no-store');
    }

    public function change(Request $request, TwoFactorAuthentication $twoFactor): JsonResponse
    {
        $data = $request->validate(['current_password' => 'required|string', 'password' => ['required', 'confirmed', 'different:current_password', PasswordRule::min(12)->letters()->numbers()],
            'code' => ['nullable', 'string', 'regex:/^[0-9]{6}$/D', 'prohibits:recovery_code'], 'recovery_code' => ['nullable', 'string', 'max:100', 'prohibits:code']]);
        $user = DB::transaction(function () use ($request, $data, $twoFactor): User {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            if (! Hash::check($data['current_password'], $user->password)) {
                throw ValidationException::withMessages(['current_password' => 'Password attuale non corretta.']);
            }
            if ($user->two_factor_confirmed_at && ! $twoFactor->verify($user, $data['code'] ?? null, $data['recovery_code'] ?? null)) {
                throw ValidationException::withMessages(['code' => 'Codice a due fattori non valido o già utilizzato. Attendi il prossimo codice oppure usa un codice di recupero.']);
            }
            $this->replacePassword($user, $data['password']);
            AuditEntry::create(['user_id' => $user->id, 'action' => 'security.password_changed', 'context' => ['other_sessions_revoked' => true]]);

            return $user;
        }, 3);
        Auth::setUser($user);
        $request->session()->forget(['security.enrollment', 'security.two_factor']);
        $request->session()->regenerate();
        $request->session()->put('auth.version', $user->auth_version);

        return response()->json(['message' => 'Password aggiornata. Le altre sessioni non potranno più accedere.', 'csrf_token' => csrf_token()])->header('Cache-Control', 'no-store');
    }

    private function replacePassword(User $user, #[\SensitiveParameter] string $password): void
    {
        Password::broker()->deleteToken($user);
        $user->forceFill(['password' => $password, 'remember_token' => Str::random(60), 'auth_version' => $user->auth_version + 1,
            'two_factor_pending_secret' => null, 'two_factor_pending_nonce' => null, 'two_factor_pending_expires_at' => null])->save();
    }
}
