<?php

namespace App\Http\Controllers;

use App\Services\RuleTemplates;
use App\Trading\CopyRuleSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class RuleTemplateController extends Controller
{
    public function index(Request $request, RuleTemplates $templates): JsonResponse
    {
        return response()->json($templates->list($request->user()->id), headers: ['Cache-Control' => 'no-store, private']);
    }

    public function store(Request $request, RuleTemplates $templates, CopyRuleSettings $settings): JsonResponse
    {
        if (array_diff(array_keys($request->all()), ['name', 'multiplier_bps', 'fixed_volume_micros', 'symbols', 'opening_policy', 'risk_policy']) !== []) {
            throw ValidationException::withMessages(['template' => 'Il modello può contenere soltanto nome, dimensionamento, simboli e filtri delle aperture.']);
        }
        if (is_string($request->input('name'))) {
            $request->merge(['name' => trim($request->input('name'))]);
        }
        $rules = $settings->rules();
        foreach (['fixed_volume_micros', 'opening_policy'] as $field) {
            $rules[$field] = ['present', ...array_filter($rules[$field], fn (mixed $rule): bool => $rule !== 'sometimes')];
        }
        $rules['symbols'] .= '|list';
        $rules['multiplier_bps'] = [...explode('|', $rules['multiplier_bps']), function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_bool($value) || is_float($value)) {
                $fail('Il moltiplicatore deve essere un numero intero di punti base.');
            }
        }];
        $data = $request->validate(['name' => 'required|string|max:80', ...$rules]);
        $result = $templates->create($request->user()->id, ['name' => $data['name'], ...$settings->canonical($data)]);

        return response()->json($result, $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store, private']);
    }

    public function destroy(Request $request, int $id, RuleTemplates $templates): Response
    {
        $templates->delete($request->user()->id, $id);

        return response()->noContent(headers: ['Cache-Control' => 'no-store, private']);
    }
}
