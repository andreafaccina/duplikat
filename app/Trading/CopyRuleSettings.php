<?php

namespace App\Trading;

class CopyRuleSettings
{
    /** @return array<string, mixed> */
    public function rules(bool $partial = false): array
    {
        return [
            'multiplier_bps' => ($partial ? 'sometimes|' : '').'required|integer|min:1|max:100000',
            ...$this->fixedVolumeRules(),
            'symbols' => ($partial ? 'sometimes|' : '').'required|array|list|min:1|max:10',
            'symbols.*' => ['required', 'string', 'distinct:strict', 'regex:/^[A-Za-z0-9_.#-]{1,40}$/D'],
            ...$this->openingPolicyRules(),
            ...app(RiskSettings::class)->policyRules(),
        ];
    }

    /** @return array<string, mixed> */
    public function mappingRules(): array
    {
        return ['symbol_mappings' => 'sometimes|array|max:10', 'symbol_mappings.*' => 'required|array:master,follower',
            'symbol_mappings.*.master' => ['required', 'string', 'regex:/^[A-Za-z0-9_.#-]{1,40}$/D'],
            'symbol_mappings.*.follower' => ['required', 'string', 'regex:/^[A-Za-z0-9_.#-]{1,40}$/D']];
    }

    /** @return array<string, mixed> */
    public function fixedVolumeRules(): array
    {
        return ['fixed_volume_micros' => ['bail', 'sometimes', 'nullable', 'integer', 'min:1', 'max:100000000',
            function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_bool($value) || is_float($value)) {
                    $fail('Il lotto fisso deve essere un numero intero di micro-lotti.');
                }
            }]];
    }

    /** @return array<string, mixed> */
    public function openingPolicyRules(): array
    {
        return ['opening_policy' => ['sometimes', 'nullable', function (string $attribute, mixed $value, \Closure $fail): void {
            if (! app(OpeningPolicy::class)->valid($value)) {
                $fail('Specifica direzioni buy/sell e fino a 28 fasce UTC valide, senza sovrapposizioni nello stesso giorno.');
            }
        }]];
    }

    /** @param array{sides: list<string>, windows: list<array{day: int, start_minute: int, end_minute: int}>|null}|null $policy */
    public function normalizeOpeningPolicy(?array $policy): ?array
    {
        if ($policy === null) {
            return null;
        }
        $sides = in_array('buy', $policy['sides'], true) ? ['buy'] : [];
        if (in_array('sell', $policy['sides'], true)) {
            $sides[] = 'sell';
        }
        $windows = $policy['windows'];
        if ($windows !== null) {
            usort($windows, fn (array $first, array $second): int => [$first['day'], $first['start_minute'], $first['end_minute']]
                <=> [$second['day'], $second['start_minute'], $second['end_minute']]);
            $windows = array_map(fn (array $window): array => ['day' => $window['day'], 'start_minute' => $window['start_minute'], 'end_minute' => $window['end_minute']], $windows);
        }

        return count($sides) === 2 && $windows === null ? null : ['sides' => $sides, 'windows' => $windows];
    }

    /**
     * @param  array<string, mixed>  $data  Validated portable settings.
     * @return array{multiplier_bps: int, fixed_volume_micros: int|null, symbols: list<string>, opening_policy: array|null}
     */
    public function canonical(array $data): array
    {
        $symbols = array_values($data['symbols']);
        sort($symbols, SORT_STRING);

        $risk = app(RiskSettings::class);
        $risk->assertCompatible($data['risk_policy'] ?? null, isset($data['fixed_volume_micros']) ? (int) $data['fixed_volume_micros'] : null);
        $canonical = ['multiplier_bps' => (int) $data['multiplier_bps'],
            'fixed_volume_micros' => isset($data['fixed_volume_micros']) ? (int) $data['fixed_volume_micros'] : null,
            'symbols' => $symbols, 'opening_policy' => $this->normalizeOpeningPolicy($data['opening_policy'] ?? null)];

        return ($data['risk_policy'] ?? null) === null ? $canonical : [...$canonical, 'risk_policy' => $risk->normalizePolicy($data['risk_policy'])];
    }

    /** @param array<string, mixed> $data Validated portable settings. */
    public function fingerprint(array $data): string
    {
        return hash('sha256', json_encode($this->canonical($data), JSON_THROW_ON_ERROR));
    }
}
