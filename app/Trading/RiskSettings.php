<?php

namespace App\Trading;

use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Validation\ValidationException;

class RiskSettings
{
    /** @return array<string, mixed> */
    public function accountRules(): array
    {
        return ['risk_limits' => ['sometimes', 'nullable', function (string $attribute, mixed $value, Closure $fail): void {
            if (! $this->validLimits($value)) {
                $fail('Specifica la valuta del conto e almeno un limite monetario valido, usando importi decimali come testo.');
            }
        }], 'economic_snapshot' => 'prohibited'];
    }

    /** @return array<string, mixed> */
    public function policyRules(): array
    {
        return ['risk_policy' => ['sometimes', 'nullable', function (string $attribute, mixed $value, Closure $fail): void {
            if (! $this->validPolicy($value)) {
                $fail('Scegli equity_proportional oppure risk_percent con risk_bps intero da 1 a 10000.');
            }
        }]];
    }

    public function validPolicy(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }
        if (! is_array($value)) {
            return false;
        }
        if (($value['mode'] ?? null) === 'equity_proportional') {
            return array_keys($value) === ['mode'];
        }

        return ($value['mode'] ?? null) === 'risk_percent' && count($value) === 2
            && is_int($value['risk_bps'] ?? null) && $value['risk_bps'] >= 1 && $value['risk_bps'] <= 10000;
    }

    public function validLimits(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }
        if (! is_array($value) || count($value) < 2 || count($value) > 5
            || ! is_string($value['currency'] ?? null) || preg_match('/^[A-Z]{3}$/D', $value['currency']) !== 1
            || array_diff(array_keys($value), ['currency', 'min_free_margin', 'min_margin_level_bps', 'max_floating_loss', 'max_trade_risk']) !== []) {
            return false;
        }
        foreach (['min_free_margin', 'max_floating_loss', 'max_trade_risk'] as $field) {
            if (array_key_exists($field, $value) && (! $this->validAmount($value[$field])
                || ($field !== 'min_free_margin' && ! BigDecimal::of($value[$field])->isPositive()))) {
                return false;
            }
        }

        return ! array_key_exists('min_margin_level_bps', $value)
            || (is_int($value['min_margin_level_bps']) && $value['min_margin_level_bps'] >= 1 && $value['min_margin_level_bps'] <= 100000000);
    }

    public function validAmount(mixed $value, bool $signed = false): bool
    {
        return is_string($value) && preg_match($signed ? '/^-?[0-9]{1,14}(\.[0-9]{1,8})?$/D' : '/^[0-9]{1,14}(\.[0-9]{1,8})?$/D', $value) === 1;
    }

    public function normalizePolicy(?array $policy): ?array
    {
        return $policy === null ? null : ($policy['mode'] === 'risk_percent'
            ? ['mode' => 'risk_percent', 'risk_bps' => $policy['risk_bps']] : ['mode' => 'equity_proportional']);
    }

    public function normalizeLimits(?array $limits): ?array
    {
        if ($limits === null) {
            return null;
        }
        $result = ['currency' => $limits['currency']];
        foreach (['min_free_margin', 'min_margin_level_bps', 'max_floating_loss', 'max_trade_risk'] as $key) {
            if (array_key_exists($key, $limits)) {
                $result[$key] = $key === 'min_margin_level_bps' ? $limits[$key] : (string) BigDecimal::of($limits[$key])->strippedOfTrailingZeros();
            }
        }

        return $result;
    }

    public function assertCompatible(?array $policy, ?int $fixedMicros): void
    {
        if ($policy !== null && $fixedMicros !== null) {
            throw ValidationException::withMessages(['risk_policy' => 'Il dimensionamento economico richiede la disattivazione del lotto fisso.']);
        }
    }

    public function assertCurrency(?array $limits, string $currency): void
    {
        if ($limits !== null && $limits['currency'] !== $currency) {
            throw ValidationException::withMessages(['risk_limits' => 'I limiti monetari devono usare la valuta verificata del conto.']);
        }
    }
}
