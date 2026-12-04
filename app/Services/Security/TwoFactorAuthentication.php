<?php

namespace App\Services\Security;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TwoFactorAuthentication
{
    public function __construct(private Totp $totp) {}

    public function enabled(User $user): bool
    {
        return $user->two_factor_confirmed_at !== null && $user->two_factor_secret !== null;
    }

    /** Caller holds the owner lock. */
    public function verify(User $user, #[\SensitiveParameter] ?string $code, #[\SensitiveParameter] ?string $recoveryCode): bool
    {
        if (! $this->enabled($user)) {
            return false;
        }
        if ($code !== null) {
            $step = $this->totp->matchingStep($user->two_factor_secret, $code, now()->getTimestamp(), $user->two_factor_last_step);
            if ($step === null) {
                return false;
            }
            $user->forceFill(['two_factor_last_step' => $step])->save();

            return true;
        }
        if ($recoveryCode === null) {
            return false;
        }
        $codes = $user->two_factor_recovery_codes ?? [];
        $candidate = hash('sha256', strtolower(trim($recoveryCode)));
        $matchingIndex = null;
        foreach ($codes as $index => $hash) {
            if (is_string($hash) && hash_equals($hash, $candidate)) {
                $matchingIndex = $index;
            }
        }
        if ($matchingIndex === null) {
            return false;
        }
        unset($codes[$matchingIndex]);
        $user->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();

        return true;
    }

    /** @return list<string> */
    public function recoveryCodes(User $user): array
    {
        $codes = [];
        for ($index = 0; $index < 10; $index++) {
            $codes[] = implode('-', str_split(bin2hex(random_bytes(12)), 6));
        }
        $user->forceFill(['two_factor_recovery_codes' => array_map(static fn (string $code): string => hash('sha256', $code), $codes)])->save();

        return $codes;
    }

    public function assertPassword(User $user, #[\SensitiveParameter] string $password): void
    {
        if (! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'Password attuale non corretta.']);
        }
    }

    public function rotateSessions(User $user, Request $request): void
    {
        $user->forceFill(['auth_version' => $user->auth_version + 1, 'remember_token' => Str::random(60)])->save();
        $request->session()->forget(['security.two_factor', 'security.enrollment']);
        $request->session()->regenerate();
        $request->session()->put('auth.version', $user->auth_version);
        Auth::setUser($user);
    }
}
