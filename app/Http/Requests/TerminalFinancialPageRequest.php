<?php

namespace App\Http\Requests;

use Brick\Math\BigDecimal;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

class TerminalFinancialPageRequest extends TerminalFinancialPlanRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $money = ['required', 'string', 'regex:/^-?(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,8})?$/D'];
        $positive = ['nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,8})?$/D'];
        $reference = ['nullable', 'string', 'regex:/^[A-Za-z0-9_.:#-]{1,100}$/D'];

        return [...parent::rules(),
            'plan_id' => ['required', 'uuid'], 'page_id' => ['required', 'uuid'],
            'index' => ['required', 'integer', 'min:0', 'max:100000000'],
            'next_index' => ['required', 'integer', 'min:0', 'max:100000000'],
            'total' => ['required', 'integer', 'min:0', 'max:100000000'],
            'complete' => ['required', 'boolean'],
            'history_digest' => ['present', 'nullable', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'reason' => ['required', 'in:ok,loaded_history_only,history_unavailable,history_changed,window_too_large,unsupported_deal,precision_unavailable'],
            'deals' => ['present', 'array', 'list', 'max:200'],
            'deals.*' => ['required', 'array:external_id,broker_time_ms,kind,basis,position_ref,order_ref,symbol,side,volume,volume_unit,price,currency,gross_profit,commission,swap,fee,cashflow,costs_complete,source_revision'],
            'deals.*.external_id' => ['required', 'string', 'distinct', 'regex:/^[A-Za-z0-9_.:#-]{1,100}$/D'],
            'deals.*.broker_time_ms' => ['required', 'integer', 'min:1', 'max:4102444799999'],
            'deals.*.kind' => ['required', 'in:open,close,cashflow,adjustment'],
            'deals.*.basis' => ['required', 'in:deal_cashflow,closed_trade'],
            'deals.*.position_ref' => ['present', ...$reference], 'deals.*.order_ref' => ['present', ...$reference],
            'deals.*.symbol' => ['present', 'nullable', 'string', 'regex:/^[A-Za-z0-9_.#-]{1,40}$/D'],
            'deals.*.side' => ['present', 'nullable', 'in:buy,sell'],
            'deals.*.volume' => ['present', ...$positive],
            'deals.*.volume_unit' => ['present', 'nullable', 'in:lots'],
            'deals.*.price' => ['present', 'nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,10})?$/D'],
            'deals.*.currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/D'],
            'deals.*.gross_profit' => $money, 'deals.*.commission' => $money,
            'deals.*.swap' => $money, 'deals.*.fee' => $money, 'deals.*.cashflow' => $money,
            'deals.*.costs_complete' => ['required', 'boolean'],
            'deals.*.source_revision' => ['present', 'nullable', 'integer', 'min:1', 'max:9007199254740991'],
        ];
    }

    public function after(): array
    {
        return [...parent::after(), function (Validator $validator): void {
            if (! is_bool($this->input('complete'))) {
                $validator->errors()->add('complete', 'È richiesto un booleano JSON.');
            }
            if ($this->input('account.platform') === 'mt5' && ! in_array($this->input('reason'), ['history_unavailable', 'history_changed', 'window_too_large'], true)
                && ! is_string($this->input('history_digest'))) {
                $validator->errors()->add('history_digest', 'Il catalogo storico richiede un fingerprint verificabile fra le pagine.');
            }
            $deals = $this->input('deals', []);
            if (! is_array($deals)) {
                return;
            }
            foreach ($deals as $index => $deal) {
                if (! is_array($deal)) {
                    continue;
                }
                if (! is_int($deal['broker_time_ms'] ?? null) || (isset($deal['source_revision']) && ! is_int($deal['source_revision']))) {
                    $validator->errors()->add("deals.$index.broker_time_ms", 'È richiesto un intero JSON.');
                }
                if (! is_bool($deal['costs_complete'] ?? null)) {
                    $validator->errors()->add("deals.$index.costs_complete", 'È richiesto un booleano JSON.');
                }
                if (($deal['source_revision'] ?? null) !== null) {
                    $validator->errors()->add("deals.$index.source_revision", 'Il terminale non espone una revisione storica verificabile.');
                }
                if (($deal['basis'] ?? null) !== ($this->input('account.platform') === 'mt4' ? 'closed_trade' : 'deal_cashflow')) {
                    $validator->errors()->add("deals.$index.basis", 'Base contabile non compatibile.');
                }
                if (($deal['volume'] ?? null) === null xor ($deal['volume_unit'] ?? null) === null) {
                    $validator->errors()->add("deals.$index.volume_unit", 'Volume e unità devono essere entrambi presenti o nulli.');
                }
                foreach (['gross_profit', 'commission', 'swap', 'fee', 'cashflow'] as $field) {
                    if ($validator->errors()->has("deals.$index.$field") || ! is_string($deal[$field] ?? null)) {
                        continue;
                    }
                    $zero = BigDecimal::of($deal[$field])->isZero();
                    if (($deal['kind'] ?? null) === 'cashflow' ? ($field === 'cashflow' ? $zero : ! $zero) : $field === 'cashflow' && ! $zero) {
                        $validator->errors()->add("deals.$index.$field", 'Movimenti di cassa e risultati economici devono restare distinti.');
                    }
                }
            }
        }];
    }

    protected function allowedFields(): array
    {
        return [...parent::allowedFields(), 'plan_id', 'page_id', 'index', 'next_index', 'total', 'complete', 'history_digest', 'reason', 'deals'];
    }

    protected function integerFields(): array
    {
        return [...parent::integerFields(), 'index', 'next_index', 'total'];
    }
}
