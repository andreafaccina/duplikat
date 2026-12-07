<?php

namespace App\Http\Controllers;

use App\Services\RuleVolumePreview;
use App\Trading\Terminal\TerminalSymbolMapping;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RuleVolumePreviewController extends Controller
{
    public function show(Request $request, RuleVolumePreview $preview, TerminalSymbolMapping $mapping): JsonResponse
    {
        $allowed = ['master_account_id', 'follower_account_id', 'symbol', 'master_volume_micros', 'multiplier_bps', 'fixed_volume_micros', 'symbol_mappings'];
        if (array_diff(array_keys($request->all()), $allowed) !== []) {
            throw ValidationException::withMessages(['preview' => 'Invia soltanto conti, simbolo e impostazioni del volume da confrontare.']);
        }
        $data = $request->validate([
            'master_account_id' => $this->integerRules(1, PHP_INT_MAX),
            'follower_account_id' => [...$this->integerRules(1, PHP_INT_MAX), 'different:master_account_id'],
            'symbol' => ['required', 'string', Rule::in(['EURUSD', 'GBPUSD'])],
            'master_volume_micros' => $this->integerRules(1, 100000000),
            'multiplier_bps' => $this->integerRules(1, 100000),
            'fixed_volume_micros' => $this->integerRules(1, 100000000, nullable: true),
            'symbol_mappings' => ['sometimes', 'array:EURUSD,GBPUSD', 'max:2'],
            'symbol_mappings.*' => ['required', 'array:master,follower'],
            'symbol_mappings.*.master' => ['required', 'string', 'regex:/^[A-Za-z0-9_.#-]{1,40}$/D'],
            'symbol_mappings.*.follower' => ['required', 'string', 'regex:/^[A-Za-z0-9_.#-]{1,40}$/D'],
        ]);
        foreach (['master_account_id', 'follower_account_id', 'master_volume_micros', 'multiplier_bps', 'fixed_volume_micros'] as $field) {
            if ($data[$field] !== null) {
                $data[$field] = (int) $data[$field];
            }
        }
        if ($data['master_account_id'] === $data['follower_account_id']) {
            throw ValidationException::withMessages(['follower_account_id' => 'Scegli due conti distinti per confrontare il dimensionamento.']);
        }
        foreach ($data['symbol_mappings'] ?? [] as $canonical => $pair) {
            if (! $mapping->validName($pair['master'], $canonical) || ! $mapping->validName($pair['follower'], $canonical)) {
                throw ValidationException::withMessages(['symbol_mappings' => 'Usa soltanto nomi esatti della stessa famiglia EURUSD o GBPUSD.']);
            }
        }

        return response()->json($preview->forUser($request->user()->id, $data), headers: ['Cache-Control' => 'no-store, private']);
    }

    /** @return list<mixed> */
    private function integerRules(int $minimum, int $maximum, bool $nullable = false): array
    {
        return ['bail', $nullable ? 'present' : 'required', ...($nullable ? ['nullable'] : []), 'integer', 'min:'.$minimum, 'max:'.$maximum,
            function (string $attribute, mixed $value, Closure $fail): void {
                if (is_bool($value) || is_float($value)) {
                    $fail('Specifica un numero intero senza arrotondamenti.');
                }
            }];
    }
}
