<?php

namespace App\Http\Requests;

use App\Models\TerminalLink;
use App\Trading\TradingEnvironment;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class TerminalFinancialPlanRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->attributes->get('terminal_link') instanceof TerminalLink && ! $this->headers->has('Origin');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'observed_at' => ['required', 'integer', 'min:1', 'max:9007199254740991'],
            'account' => ['required', 'array:platform,login,server,demo,live_opt_in,currency'],
            'account.platform' => ['required', 'in:mt4,mt5'],
            'account.login' => ['required', 'string', 'regex:/^[1-9][0-9]{0,19}$/D'],
            'account.server' => ['required', 'string', 'max:80'],
            'account.demo' => ['required', 'boolean'],
            'account.live_opt_in' => ['sometimes', 'boolean'],
            'account.currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/D'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (array_diff(array_keys($this->all()), $this->allowedFields()) !== []) {
                $validator->errors()->add('request', 'Campi non previsti.');
            }
            foreach ($this->integerFields() as $field) {
                $value = $this->input($field);
                if ($value !== null && ! is_int($value)) {
                    $validator->errors()->add($field, 'È richiesto un intero JSON.');
                }
            }
            if (! is_bool($this->input('account.demo')) || $this->has('account.live_opt_in') && ! is_bool($this->input('account.live_opt_in'))) {
                $validator->errors()->add('account.demo', 'È richiesto un ambiente booleano JSON.');
            }
            if ($this->input('account.demo') === false && ($this->input('account.live_opt_in') !== true || ! app(TradingEnvironment::class)->enabled('live'))) {
                $validator->errors()->add('account.live_opt_in', 'L’ambiente live richiede autorizzazione esplicita sul server e nel reporter.');
            }
        }];
    }

    protected function allowedFields(): array
    {
        return ['observed_at', 'account'];
    }

    protected function integerFields(): array
    {
        return ['observed_at'];
    }
}
