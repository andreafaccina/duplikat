<?php

namespace App\Http\Requests;

use App\Models\TerminalLink;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class TerminalExchangeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->attributes->get('terminal_link') instanceof TerminalLink;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'session_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{12,100}$/D'],
            'sequence' => 'required|integer|min:1|max:9007199254740991',
            'observed_at' => 'required|integer|min:1',
            'account' => 'required|array:platform,login,server,demo,hedged,connected,trade_allowed,currency',
            'account.platform' => 'required|in:mt4,mt5',
            'account.login' => ['required', 'string', 'regex:/^[1-9][0-9]{0,19}$/D'],
            'account.server' => 'required|string|max:80',
            'account.demo' => 'required|boolean|accepted',
            'account.hedged' => 'required|boolean|accepted',
            'account.connected' => 'required|boolean',
            'account.trade_allowed' => 'required|boolean',
            'account.currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/D'],
            'continuity_ok' => 'required|boolean',
            'symbols' => 'present|array|max:500',
            'symbols.*' => 'required|array:name,min_lot_micros,max_lot_micros,lot_step_micros,contract_size,digits,base_currency,quote_currency',
            'symbols.*.base_currency' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{3}$/D'],
            'symbols.*.quote_currency' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{3}$/D'],
            'symbols.*.name' => ['required', 'string', 'distinct', 'regex:/^[A-Za-z0-9_.#-]{1,40}$/D'],
            'symbols.*.min_lot_micros' => 'required|integer|min:1|max:1000000000000',
            'symbols.*.max_lot_micros' => 'required|integer|min:1|max:1000000000000',
            'symbols.*.lot_step_micros' => 'required|integer|min:1|max:1000000000000',
            'symbols.*.contract_size' => ['required', 'string', 'regex:/^[0-9]{1,12}(\.[0-9]{1,8})?$/D', 'numeric', 'gt:0'],
            'symbols.*.digits' => 'required|integer|min:0|max:10',
            'positions' => 'present|array|max:200',
            'positions.*' => 'required|array:position_ref,ticket,symbol,side,volume_micros,opened_at,stop_loss,take_profit,magic,comment',
            'positions.*.position_ref' => ['required', 'string', 'distinct', 'regex:/^[A-Za-z0-9_-]{1,80}$/D'],
            'positions.*.ticket' => ['required', 'string', 'distinct', 'regex:/^[1-9][0-9]{0,19}$/D'],
            'positions.*.symbol' => ['required', 'string', 'regex:/^[A-Za-z0-9_.#-]{1,40}$/D'],
            'positions.*.side' => 'required|in:buy,sell',
            'positions.*.volume_micros' => 'required|integer|min:1|max:1000000000000',
            'positions.*.opened_at' => 'required|integer|min:1',
            'positions.*.stop_loss' => ['required', 'string', 'regex:/^[0-9]{1,12}(\.[0-9]{1,10})?$/D'],
            'positions.*.take_profit' => ['required', 'string', 'regex:/^[0-9]{1,12}(\.[0-9]{1,10})?$/D'],
            'positions.*.magic' => 'required|integer|min:-9223372036854775807|max:9223372036854775807',
            'positions.*.comment' => 'present|nullable|string|max:160',
            'receipts' => 'present|array|max:1',
            'receipts.*' => 'required|array:command_id,status,ticket,volume_micros,error_code',
            'receipts.*.command_id' => 'required|uuid',
            'receipts.*.status' => 'required|in:filled,rejected,unknown',
            'receipts.*.ticket' => ['nullable', 'string', 'regex:/^[1-9][0-9]{0,19}$/D'],
            'receipts.*.volume_micros' => 'nullable|integer|min:0|max:1000000000000',
            'receipts.*.error_code' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]{1,80}$/D'],
        ];
    }
}
