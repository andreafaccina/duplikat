<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Security\TwoFactorAuthentication;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name' => 'required|string|max:80', 'email' => 'required|email|max:254|unique:users,email',
            'password' => ['required', 'confirmed', Password::min(12)->letters()->numbers()],
        ]);
        $user = DB::transaction(function () use ($data): User {
            $user = User::create($data)->refresh();
            event(new Registered($user));

            return $user;
        }, 3);
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('auth.version', $user->auth_version);

        return response()->json(['user' => $user, 'csrf_token' => csrf_token()], 201)->header('Cache-Control', 'no-store');
    }

    public function login(Request $request, TwoFactorAuthentication $twoFactor): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $guard = Auth::guard();
        if (! $guard->validate($data)) {
            throw ValidationException::withMessages(['email' => 'Credenziali non valide.']);
        }
        $validated = $guard->getLastAttempted();
        $user = DB::transaction(function () use ($validated): User {
            $current = User::whereKey($validated->id)->lockForUpdate()->firstOrFail();
            if ($current->auth_version !== $validated->auth_version || ! hash_equals($current->password, $validated->password)) {
                throw ValidationException::withMessages(['email' => 'Credenziali non valide. Ripeti l’accesso.']);
            }

            return $current;
        }, 3);
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        if ($twoFactor->enabled($user)) {
            $request->session()->put('security.two_factor', ['user_id' => $user->id, 'auth_version' => $user->auth_version,
                'expires_at' => now()->addMinutes(5)->getTimestamp(), 'attempts' => 0]);

            return response()->json(['two_factor_required' => true, 'csrf_token' => csrf_token()], 202)->header('Cache-Control', 'no-store');
        }
        Auth::login($user);
        $request->session()->put('auth.version', $user->auth_version);

        return response()->json(['user' => $user, 'csrf_token' => csrf_token()])->header('Cache-Control', 'no-store');
    }

    public function challenge(Request $request, TwoFactorAuthentication $twoFactor): JsonResponse
    {
        $data = $request->validate($this->factorRules());
        $pending = $request->session()->get('security.two_factor');
        if (! is_array($pending) || ! isset($pending['user_id'], $pending['auth_version'], $pending['expires_at'], $pending['attempts'])
            || $pending['expires_at'] <= now()->getTimestamp() || $pending['attempts'] >= 5) {
            $request->session()->forget('security.two_factor');
            abort(401, 'Verifica a due fattori scaduta. Ripeti l’accesso.');
        }
        $result = DB::transaction(function () use ($pending, $data, $twoFactor): array {
            $user = User::whereKey($pending['user_id'])->lockForUpdate()->first();
            if (! $user || $user->auth_version !== $pending['auth_version'] || ! $twoFactor->enabled($user)) {
                return ['expired' => true, 'user' => null];
            }
            if (! $twoFactor->verify($user, $data['code'] ?? null, $data['recovery_code'] ?? null)) {
                return ['expired' => false, 'user' => null];
            }
            AuditEntry::create(['user_id' => $user->id, 'action' => 'security.two_factor_login', 'context' => ['recovery_code' => isset($data['recovery_code'])]]);

            return ['expired' => false, 'user' => $user];
        }, 3);
        if ($result['expired']) {
            $request->session()->forget('security.two_factor');
            abort(401, 'Verifica a due fattori scaduta. Ripeti l’accesso.');
        }
        if (! $result['user']) {
            $pending['attempts']++;
            if ($pending['attempts'] >= 5) {
                $request->session()->forget('security.two_factor');
            } else {
                $request->session()->put('security.two_factor', $pending);
            }
            throw ValidationException::withMessages(['code' => 'Codice non valido o già utilizzato.']);
        }
        $request->session()->forget('security.two_factor');
        $request->session()->regenerate();
        Auth::login($result['user']);
        $request->session()->put('auth.version', $result['user']->auth_version);

        return response()->json(['user' => $result['user'], 'csrf_token' => csrf_token()])->header('Cache-Control', 'no-store');
    }

    public function cancelChallenge(Request $request): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['csrf_token' => csrf_token()])->header('Cache-Control', 'no-store');
    }

    public function logout(Request $request): Response
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent()->header('Cache-Control', 'no-store');
    }

    /** @return array<string, string> */
    private function factorRules(): array
    {
        return [
            'code' => 'required_without:recovery_code|prohibits:recovery_code|nullable|string|regex:/^[0-9]{6}$/D',
            'recovery_code' => 'required_without:code|prohibits:code|nullable|string|regex:/^[a-fA-F0-9]{6}(?:-[a-fA-F0-9]{6}){3}$/D',
        ];
    }
}
