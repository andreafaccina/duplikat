<?php

namespace App\Http\Requests;

use App\Models\TerminalLink;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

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
            'account' => 'required|array:platform,login,server,demo,live_opt_in,hedged,connected,trade_allowed,currency,economics',
            'account.platform' => 'required|in:mt4,mt5',
            'account.login' => ['required', 'string', 'regex:/^[1-9][0-9]{0,19}$/D'],
            'account.server' => 'required|string|max:80',
            'account.demo' => 'required|boolean',
            'account.live_opt_in' => 'sometimes|boolean',
            'account.hedged' => 'required|boolean',
            'account.connected' => 'required|boolean',
            'account.trade_allowed' => 'required|boolean',
            'account.currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/D'],
            'account.economics' => 'sometimes|nullable|array:balance,equity,margin_used,free_margin,unrealized_pnl',
            'account.economics.balance' => ['required_with:account.economics', 'string', 'regex:/^-?[0-9]{1,14}(\.[0-9]{1,8})?$/D'],
            'account.economics.equity' => ['required_with:account.economics', 'string', 'regex:/^-?[0-9]{1,14}(\.[0-9]{1,8})?$/D'],
            'account.economics.margin_used' => ['required_with:account.economics', 'string', 'regex:/^[0-9]{1,14}(\.[0-9]{1,8})?$/D'],
            'account.economics.free_margin' => ['required_with:account.economics', 'string', 'regex:/^-?[0-9]{1,14}(\.[0-9]{1,8})?$/D'],
            'account.economics.unrealized_pnl' => ['required_with:account.economics', 'string', 'regex:/^-?[0-9]{1,14}(\.[0-9]{1,8})?$/D'],
            'continuity_ok' => 'required|boolean',
            'event_journal' => ['sometimes', 'array:stream_id,capture_complete,events'],
            'event_journal.stream_id' => ['required_with:event_journal', 'uuid'],
            'event_journal.capture_complete' => ['required_with:event_journal', 'boolean'],
            'event_journal.events' => ['present_with:event_journal', 'array', 'list', 'max:32'],
            'event_journal.events.*' => ['required', 'array:sequence,event_id,kind,position_ref,ticket,symbol,side,volume_micros,occurred_at,stop_loss,take_profit'],
            'event_journal.events.*.sequence' => ['required', 'integer', 'min:1', 'max:9007199254740991'],
            'event_journal.events.*.event_id' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'event_journal.events.*.kind' => ['required', 'in:open,close,amend,deal'],
            'event_journal.events.*.position_ref' => ['required', 'string', 'regex:/^[A-Za-z0-9_.:#-]{1,100}$/D'],
            'event_journal.events.*.ticket' => ['required', 'string', 'regex:/^[1-9][0-9]{0,19}$/D'],
            'event_journal.events.*.symbol' => ['required', 'string', 'regex:/^[A-Za-z0-9_.#-]{1,40}$/D'],
            'event_journal.events.*.side' => ['required', 'in:buy,sell'],
            'event_journal.events.*.volume_micros' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'event_journal.events.*.occurred_at' => ['required', 'integer', 'min:1', 'max:4102444799999'],
            'event_journal.events.*.stop_loss' => ['required', 'string', 'regex:/^[0-9]{1,14}(\.[0-9]{1,10})?$/D'],
            'event_journal.events.*.take_profit' => ['required', 'string', 'regex:/^[0-9]{1,14}(\.[0-9]{1,10})?$/D'],
            'netting_proof' => 'sometimes|nullable|array:version,complete,from_ms,to_ms,pending_symbols,deals',
            'netting_proof.version' => 'required_with:netting_proof|integer|in:1',
            'netting_proof.complete' => 'required_with:netting_proof|boolean',
            'netting_proof.from_ms' => 'required_with:netting_proof|integer|min:1',
            'netting_proof.to_ms' => 'required_with:netting_proof|integer|min:1',
            'netting_proof.pending_symbols' => 'present_with:netting_proof|array|max:500',
            'netting_proof.pending_symbols.*' => ['required', 'string', 'distinct', 'regex:/^[A-Za-z0-9_.#-]{1,40}$/D'],
            'netting_proof.deals' => 'present_with:netting_proof|array|max:2000',
            'netting_proof.deals.*' => 'required|array:id,position_ref,symbol,side,entry,volume_micros,magic,comment,reason,time_ms',
            'netting_proof.deals.*.id' => ['required', 'string', 'distinct', 'regex:/^[1-9][0-9]{0,19}$/D'],
            'netting_proof.deals.*.position_ref' => ['required', 'string', 'regex:/^[1-9][0-9]{0,19}$/D'],
            'netting_proof.deals.*.symbol' => ['required', 'string', 'regex:/^[A-Za-z0-9_.#-]{1,40}$/D'],
            'netting_proof.deals.*.side' => 'required|in:buy,sell',
            'netting_proof.deals.*.entry' => 'required|in:in,out,inout',
            'netting_proof.deals.*.volume_micros' => 'required|integer|min:1|max:1000000000000',
            'netting_proof.deals.*.magic' => 'required|integer|min:0|max:9223372036854775807',
            'netting_proof.deals.*.comment' => 'present|string|max:160',
            'netting_proof.deals.*.reason' => 'required|in:client,mobile,web,expert,sl,tp,so,other',
            'netting_proof.deals.*.time_ms' => 'required|integer|min:1',
            'symbols' => 'present|array|max:500',
            'symbols.*' => 'required|array:name,min_lot_micros,max_lot_micros,lot_step_micros,contract_size,digits,base_currency,quote_currency,isin,expiration_at,economics',
            'symbols.*.base_currency' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z][A-Z0-9]{0,15}$/D'],
            'symbols.*.quote_currency' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z][A-Z0-9]{0,15}$/D'],
            'symbols.*.isin' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{2}[A-Z0-9]{9}[0-9]$/D'],
            'symbols.*.expiration_at' => 'sometimes|nullable|integer|min:1',
            'symbols.*.economics' => 'sometimes|nullable|array:tick_size,tick_value_loss,currency,bid,ask,linear',
            'symbols.*.economics.tick_size' => ['required_with:symbols.*.economics', 'string', 'regex:/^[0-9]{1,14}(\.[0-9]{1,10})?$/D'],
            'symbols.*.economics.tick_value_loss' => ['required_with:symbols.*.economics', 'string', 'regex:/^[0-9]{1,14}(\.[0-9]{1,10})?$/D'],
            'symbols.*.economics.bid' => ['required_with:symbols.*.economics', 'string', 'regex:/^[0-9]{1,14}(\.[0-9]{1,10})?$/D'],
            'symbols.*.economics.ask' => ['required_with:symbols.*.economics', 'string', 'regex:/^[0-9]{1,14}(\.[0-9]{1,10})?$/D'],
            'symbols.*.economics.currency' => ['required_with:symbols.*.economics', 'string', 'regex:/^[A-Z]{3}$/D'],
            'symbols.*.economics.linear' => 'required_with:symbols.*.economics|boolean',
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

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! is_bool($this->input('account.demo')) || $this->has('account.live_opt_in') && ! is_bool($this->input('account.live_opt_in'))) {
                $validator->errors()->add('account.demo', 'Ambiente e consenso richiedono booleani JSON.');
            }
            if ($this->input('account.demo') === false && $this->input('account.live_opt_in') !== true) {
                $validator->errors()->add('account.live_opt_in', 'Il terminale live richiede consenso esplicito.');
            }
            if ($this->has('event_journal')) {
                if (! is_bool($this->input('event_journal.capture_complete'))) {
                    $validator->errors()->add('event_journal.capture_complete', 'È richiesto un booleano JSON.');
                }
                $events = $this->input('event_journal.events', []);
                foreach (is_array($events) ? $events : [] as $index => $event) {
                    foreach (['sequence', 'volume_micros', 'occurred_at'] as $field) {
                        if (! is_array($event) || ! is_int($event[$field] ?? null)) {
                            $validator->errors()->add("event_journal.events.$index.$field", 'È richiesto un intero JSON.');
                        }
                    }
                    if (is_array($event) && is_int($event['volume_micros'] ?? null)
                        && (($event['kind'] ?? null) === 'close' ? $event['volume_micros'] !== 0 : $event['volume_micros'] < 1)) {
                        $validator->errors()->add("event_journal.events.$index.volume_micros", 'Volume incoerente con il tipo di evento.');
                    }
                }
            }
        }];
    }
}
