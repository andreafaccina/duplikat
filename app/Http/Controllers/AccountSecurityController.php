<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Security\Totp;
use App\Services\Security\TwoFactorAuthentication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountSecurityController extends Controller
{
    public function index(Request $request, TwoFactorAuthentication $twoFactor): JsonResponse
    {
        $user = $request->user();

        return response()->json(['email_verified' => $user->hasVerifiedEmail(), 'two_factor_enabled' => $twoFactor->enabled($user),
            'recovery_codes_remaining' => count($user->two_factor_recovery_codes ?? [])])->header('Cache-Control', 'no-store');
    }

    public function setup(Request $request, TwoFactorAuthentication $twoFactor, Totp $totp): JsonResponse
    {
        $data = $request->validate(['current_password' => 'required|string|max:4096']);
        $result = DB::transaction(function () use ($request, $data, $twoFactor, $totp): array {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $this->assertCurrent($request, $user);
            $twoFactor->assertPassword($user, $data['current_password']);
            abort_if($twoFactor->enabled($user), 409, 'L’autenticazione a due fattori è già attiva.');
            $secret = $totp->secret();
            $nonce = bin2hex(random_bytes(32));
            $expires = now()->addMinutes(10);
            $user->forceFill(['two_factor_pending_secret' => $secret, 'two_factor_pending_nonce' => hash('sha256', $nonce), 'two_factor_pending_expires_at' => $expires])->save();
            $request->session()->put('security.enrollment', ['nonce' => $nonce, 'auth_version' => $user->auth_version]);

            return ['secret' => $secret, 'otpauth_uri' => $totp->uri($secret, $user->email), 'expires_at' => $expires->toIso8601String()];
        }, 3);

        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    public function confirm(Request $request, TwoFactorAuthentication $twoFactor, Totp $totp): JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|regex:/^[0-9]{6}$/D']);
        $codes = DB::transaction(function () use ($request, $data, $twoFactor, $totp): array {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $this->assertCurrent($request, $user);
            $pending = $request->session()->get('security.enrollment');
            abort_unless(is_array($pending) && is_string($pending['nonce'] ?? null) && ($pending['auth_version'] ?? null) === $user->auth_version
                && $user->two_factor_pending_secret && $user->two_factor_pending_nonce && $user->two_factor_pending_expires_at?->isFuture()
                && hash_equals($user->two_factor_pending_nonce, hash('sha256', $pending['nonce'])) && ! $twoFactor->enabled($user), 409, 'Configurazione scaduta o avviata da un’altra sessione. Ripeti la procedura.');
            $step = $totp->matchingStep($user->two_factor_pending_secret, $data['code'], now()->getTimestamp());
            if ($step === null) {
                throw ValidationException::withMessages(['code' => 'Codice non valido.']);
            }
            $user->forceFill(['two_factor_secret' => $user->two_factor_pending_secret, 'two_factor_confirmed_at' => now(), 'two_factor_last_step' => $step,
                'two_factor_pending_secret' => null, 'two_factor_pending_nonce' => null, 'two_factor_pending_expires_at' => null])->save();
            $codes = $twoFactor->recoveryCodes($user);
            $twoFactor->rotateSessions($user, $request);
            AuditEntry::create(['user_id' => $user->id, 'action' => 'security.two_factor_enabled', 'context' => []]);

            return $codes;
        }, 3);

        return response()->json(['two_factor_enabled' => true, 'recovery_codes' => $codes, 'csrf_token' => csrf_token()])->header('Cache-Control', 'no-store');
    }

    public function disable(Request $request, TwoFactorAuthentication $twoFactor): JsonResponse
    {
        $data = $request->validate(['current_password' => 'required|string|max:4096', ...$this->factorRules()]);
        DB::transaction(function () use ($request, $data, $twoFactor): void {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $this->assertCurrent($request, $user);
            $twoFactor->assertPassword($user, $data['current_password']);
            if (! $twoFactor->verify($user, $data['code'] ?? null, $data['recovery_code'] ?? null)) {
                throw ValidationException::withMessages(['code' => 'Codice non valido o già utilizzato.']);
            }
            $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null, 'two_factor_recovery_codes' => null,
                'two_factor_pending_secret' => null, 'two_factor_pending_nonce' => null, 'two_factor_pending_expires_at' => null])->save();
            $twoFactor->rotateSessions($user, $request);
            AuditEntry::create(['user_id' => $user->id, 'action' => 'security.two_factor_disabled', 'context' => []]);
        }, 3);

        return response()->json(['two_factor_enabled' => false, 'csrf_token' => csrf_token()])->header('Cache-Control', 'no-store');
    }

    public function recoveryCodes(Request $request, TwoFactorAuthentication $twoFactor): JsonResponse
    {
        $data = $request->validate(['current_password' => 'required|string|max:4096', ...$this->factorRules()]);
        $codes = DB::transaction(function () use ($request, $data, $twoFactor): array {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $this->assertCurrent($request, $user);
            $twoFactor->assertPassword($user, $data['current_password']);
            if (! $twoFactor->verify($user, $data['code'] ?? null, $data['recovery_code'] ?? null)) {
                throw ValidationException::withMessages(['code' => 'Codice non valido o già utilizzato.']);
            }
            $codes = $twoFactor->recoveryCodes($user);
            $twoFactor->rotateSessions($user, $request);
            AuditEntry::create(['user_id' => $user->id, 'action' => 'security.recovery_codes_regenerated', 'context' => []]);

            return $codes;
        }, 3);

        return response()->json(['recovery_codes' => $codes, 'csrf_token' => csrf_token()])->header('Cache-Control', 'no-store');
    }

    private function assertCurrent(Request $request, User $user): void
    {
        $version = $request->session()->get('auth.version');
        abort_unless(($version === null && $user->auth_version === 0) || $version === $user->auth_version, 401, 'Sessione scaduta. Accedi nuovamente.');
    }

    /** @return array<string, string> */
    private function factorRules(): array
    {
        return ['code' => 'required_without:recovery_code|prohibits:recovery_code|nullable|string|regex:/^[0-9]{6}$/D',
            'recovery_code' => 'required_without:code|prohibits:code|nullable|string|regex:/^[a-fA-F0-9]{6}(?:-[a-fA-F0-9]{6}){3}$/D'];
    }
}
