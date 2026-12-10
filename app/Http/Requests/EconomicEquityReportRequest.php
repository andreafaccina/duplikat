<?php

namespace App\Http\Requests;

use App\Models\TradingAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class EconomicEquityReportRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'account_id' => ['required', 'integer', 'min:1', 'max:'.PHP_INT_MAX],
            'date_from' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:1970-01-01'],
            'date_to' => ['required', 'string', 'date_format:Y-m-d', 'before_or_equal:2100-12-30'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $now = CarbonImmutable::now('UTC');
        foreach (['date_from' => $now->startOfMonth()->toDateString(), 'date_to' => $now->toDateString()] as $name => $value) {
            if (! $this->has($name)) {
                $this->merge([$name => $value]);
            }
        }
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (array_diff(array_keys($this->all()), ['account_id', 'date_from', 'date_to']) !== []) {
                $validator->errors()->add('request', 'Campi non previsti per la serie equity del conto.');
            }
            if (is_bool($this->input('account_id')) || is_float($this->input('account_id'))) {
                $validator->errors()->add('account_id', 'Richiesto un identificativo intero.');
            }
            if (! $validator->errors()->hasAny(['date_from', 'date_to'])) {
                $from = CarbonImmutable::parse($this->input('date_from'), 'UTC');
                $to = CarbonImmutable::parse($this->input('date_to'), 'UTC');
                if ($to->lt($from) || $to->gt($from->addDays(365)) || $to->gt(CarbonImmutable::now('UTC')->startOfDay())) {
                    $validator->errors()->add('date_to', 'Scegli un periodo ordinato di massimo 366 giorni, estremi inclusi.');
                }
            }
            if (! $validator->errors()->has('account_id')) {
                abort_unless(TradingAccount::where('user_id', $this->user()->id)->whereKey((int) $this->input('account_id'))->exists(), 404);
            }
        }];
    }

    /** @return array{account_id:int,date_from:string,date_to:string} */
    public function filters(): array
    {
        return ['account_id' => (int) $this->validated('account_id'), 'date_from' => $this->validated('date_from'), 'date_to' => $this->validated('date_to')];
    }
}
