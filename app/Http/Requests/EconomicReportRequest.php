<?php

namespace App\Http\Requests;

use App\Models\CopyRule;
use App\Models\TradingAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Pagination\Cursor;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class EconomicReportRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $now = CarbonImmutable::now('UTC');
        foreach (['date_from' => $now->startOfMonth()->toDateString(), 'date_to' => $now->toDateString(), 'source' => 'all', 'scope' => 'all'] as $name => $value) {
            if (! $this->has($name)) {
                $this->merge([$name => $value]);
            }
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'date_from' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:1970-01-01'],
            'date_to' => ['required', 'string', 'date_format:Y-m-d', 'before_or_equal:2100-12-30'],
            'source' => ['required', 'string', Rule::in(['all', 'mt4', 'mt5', 'ctrader'])],
            'scope' => ['required', 'string', Rule::in(['all', 'copied'])],
            'account_id' => $this->identifier(), 'rule_id' => $this->identifier(),
            'symbol' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_.#-]{1,40}$/D'],
            'currency' => ['nullable', 'string', 'regex:/^[A-Z][A-Z0-9]{2,11}$/D'],
            'cursor' => $this->routeIs('economic-reports.deals') ? ['sometimes', 'string', 'max:2048'] : ['prohibited'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $validator->errors()->hasAny(['date_from', 'date_to'])) {
                $from = CarbonImmutable::parse($this->input('date_from'), 'UTC');
                $to = CarbonImmutable::parse($this->input('date_to'), 'UTC');
                if ($to->lt($from) || $to->gt($from->addDays(365)) || $to->gt(CarbonImmutable::now('UTC')->startOfDay())) {
                    $validator->errors()->add('date_to', 'Scegli un periodo ordinato di massimo 366 giorni, estremi inclusi.');
                }
            }
            if (! $validator->errors()->has('cursor') && $this->has('cursor') && $this->reportCursor() === null) {
                $validator->errors()->add('cursor', 'Il cursore economico non è valido.');
            }
            if ($validator->errors()->isEmpty()) {
                foreach (['account_id' => TradingAccount::class, 'rule_id' => CopyRule::class] as $field => $model) {
                    if ($this->input($field) !== null) {
                        $model::where('user_id', $this->user()->id)->findOrFail((int) $this->input($field), ['id']);
                    }
                }
            }
        }];
    }

    public function filters(): array
    {
        $filters = $this->safe()->only(['date_from', 'date_to', 'source', 'scope', 'account_id', 'rule_id', 'symbol', 'currency']);
        foreach (['account_id', 'rule_id'] as $field) {
            if (isset($filters[$field])) {
                $filters[$field] = (int) $filters[$field];
            }
        }

        return array_filter($filters, fn (mixed $value): bool => $value !== null && $value !== '');
    }

    public function reportCursor(): ?Cursor
    {
        $value = $this->input('cursor');
        if (! is_string($value) || strlen($value) > 2048 || preg_match('/^[A-Za-z0-9_-]+$/D', $value) !== 1) {
            return null;
        }
        $cursor = Cursor::fromEncoded($value);
        $parameters = $cursor?->toArray();
        if (! is_array($parameters) || count($parameters) !== 3 || ($parameters['_pointsToNextItems'] ?? null) !== true) {
            return null;
        }
        foreach (['id', 'occurred_at_ms'] as $key) {
            $number = $parameters[$key] ?? null;
            if ((! is_int($number) && ! is_string($number)) || preg_match('/^[0-9]{1,16}$/D', (string) $number) !== 1
                || filter_var($number, FILTER_VALIDATE_INT, ['options' => ['min_range' => $key === 'id' ? 1 : 0]]) === false) {
                return null;
            }
        }

        return $cursor;
    }

    private function identifier(): array
    {
        return ['bail', 'nullable', 'integer', 'min:1', 'max:'.PHP_INT_MAX, function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_bool($value) || is_float($value)) {
                $fail('Il riferimento deve essere un intero positivo.');
            }
        }];
    }
}
