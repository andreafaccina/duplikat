<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\CTraderSymbol;
use App\Models\PaperPosition;
use App\Models\TerminalLink;
use App\Models\TradeEvent;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Services\EventIngestor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TradingController extends Controller
{
    public function overview(Request $r)
    {
        $uid = $r->user()->id;

        return response()->json([
            'user' => $r->user(),
            'accounts' => TradingAccount::where('user_id', $uid)->orderBy('id')->limit(100)->get(),
            'rules' => CopyRule::where('user_id', $uid)->orderBy('id')->limit(100)->get(),
            'positions' => PaperPosition::join('copy_rules as r', 'r.id', '=', 'paper_positions.copy_rule_id')
                ->join('trade_events as e', function ($join) {
                    $join->on('e.master_account_id', '=', 'r.master_account_id')->on('e.position_ref', '=', 'paper_positions.position_ref')->where('e.kind', 'open');
                })->where('paper_positions.user_id', $uid)->where('paper_positions.status', 'open')
                ->select('paper_positions.*', 'e.volume_micros as master_volume_micros', 'r.master_account_id')
                ->orderByDesc('paper_positions.id')->limit(100)->get(),
            'stats' => [
                'accounts' => TradingAccount::where('user_id', $uid)->count(),
                'active_rules' => CopyRule::where('user_id', $uid)->where('enabled', true)->count(),
                'open_positions' => PaperPosition::where('user_id', $uid)->where('status', 'open')->count(),
                'pending' => CopyExecution::where('user_id', $uid)->where('status', 'pending')->count(),
                'failed' => CopyExecution::where('user_id', $uid)->where('status', 'failed')->count(),
                'simulated' => CopyExecution::where('user_id', $uid)->where('status', 'simulated')->count(),
                'rejected' => CopyExecution::where('user_id', $uid)->where('status', 'rejected')->count(),
            ],
        ]);
    }

    public function accounts(Request $r)
    {
        return TradingAccount::where('user_id', $r->user()->id)->orderBy('id')->cursorPaginate(50);
    }

    public function createAccount(Request $r)
    {
        $data = $r->validate([
            'name' => 'required|string|max:80', 'platform' => ['required', Rule::in(['mt4', 'mt5', 'ctrader', 'paper'])],
            'broker' => 'required|string|max:80', 'login' => 'required|string|max:80',
            'max_order_micros' => 'required|integer|min:10000|max:100000000',
            'max_exposure_micros' => 'required|integer|min:10000|max:1000000000|gte:max_order_micros',
        ]);
        $account = $this->mutate($r, function () use ($r, $data) {
            if (TradingAccount::where('user_id', $r->user()->id)->count() >= 100) {
                $this->invalid('Limite MVP: 100 conti per utente.');
            }
            if (TradingAccount::where('user_id', $r->user()->id)->where('platform', $data['platform'])->where('broker', $data['broker'])->where('login', $data['login'])->exists()) {
                $this->invalid('Conto già registrato.');
            }
            $account = TradingAccount::create([...$data, 'user_id' => $r->user()->id]);
            $account->refresh();
            $this->audit($r, 'account.created', ['account_id' => $account->id]);

            return $account;
        });

        return response()->json($account, 201);
    }

    public function updateAccount(Request $r, int $id)
    {
        $data = $r->validate([
            'status' => ['sometimes', 'required', Rule::in(['active', 'paused'])],
            'max_order_micros' => 'sometimes|required|integer|min:10000|max:100000000',
            'max_exposure_micros' => 'sometimes|required|integer|min:10000|max:1000000000',
        ]);

        return $this->mutate($r, function () use ($r, $id, $data) {
            $a = TradingAccount::where('user_id', $r->user()->id)->findOrFail($id);
            if (($data['max_order_micros'] ?? $a->max_order_micros) > ($data['max_exposure_micros'] ?? $a->max_exposure_micros)) {
                $this->invalid('Esposizione massima inferiore al limite per ordine.');
            }
            $a->update($data);
            $this->audit($r, 'account.updated', ['account_id' => $a->id, 'changes' => $data]);

            return $a;
        });
    }

    public function createRule(Request $r, Entitlements $entitlements)
    {
        $data = $r->validate([
            'master_account_id' => 'required|integer', 'follower_account_id' => 'required|integer|different:master_account_id',
            'multiplier_bps' => 'required|integer|min:1|max:100000',
            'symbols' => 'required|array|min:1|max:2', 'symbols.*' => ['required', 'distinct', Rule::in(['EURUSD', 'GBPUSD'])],
        ]);
        $rule = $this->mutate($r, function () use ($r, $data, $entitlements) {
            $accounts = [];
            foreach (['master_account_id', 'follower_account_id'] as $key) {
                $accounts[] = TradingAccount::where('user_id', $r->user()->id)->findOrFail($data[$key]);
            }
            $this->validateCopyEnvironment($accounts[0], $accounts[1], $data['symbols']);
            if (CopyRule::where('follower_account_id', $data['follower_account_id'])->exists()) {
                $this->invalid('Un follower può avere un solo master nel MVP.');
            }
            if (CopyRule::where('follower_account_id', $data['master_account_id'])->exists() || CopyRule::where('master_account_id', $data['follower_account_id'])->exists()) {
                $this->invalid('Catene e cicli di copia non ammessi.');
            }
            if (TradeEvent::where('master_account_id', $data['follower_account_id'])->exists()) {
                $this->invalid('Un conto con eventi master non può diventare follower.');
            }
            if (! $entitlements->canEnableRule($r->user()->id)) {
                throw ValidationException::withMessages(['plan' => 'Il piano non consente altre coppie master/follower attive. Disattiva una regola o cambia piano.']);
            }
            $rule = CopyRule::create([...$data, 'user_id' => $r->user()->id]);
            $this->audit($r, 'rule.created', ['rule_id' => $rule->id]);

            return $rule;
        });

        return response()->json($rule, 201);
    }

    public function updateRule(Request $r, int $id, Entitlements $entitlements)
    {
        $data = $r->validate([
            'enabled' => 'sometimes|required|boolean', 'multiplier_bps' => 'sometimes|required|integer|min:1|max:100000',
            'symbols' => 'sometimes|required|array|min:1|max:2', 'symbols.*' => ['required', 'distinct', Rule::in(['EURUSD', 'GBPUSD'])],
        ]);

        return $this->mutate($r, function () use ($r, $id, $data, $entitlements) {
            $rule = CopyRule::where('user_id', $r->user()->id)->findOrFail($id);
            if (($data['enabled'] ?? false) && ! $rule->enabled && ! $entitlements->canEnableRule($r->user()->id, $rule->id)) {
                throw ValidationException::withMessages(['plan' => 'Il piano non consente altre coppie master/follower attive. Disattiva una regola o cambia piano.']);
            }
            if (($data['enabled'] ?? null) !== false || isset($data['symbols']) || isset($data['multiplier_bps'])) {
                $this->validateCopyEnvironment(TradingAccount::findOrFail($rule->master_account_id), TradingAccount::findOrFail($rule->follower_account_id), $data['symbols'] ?? $rule->symbols);
            }
            $rule->update($data);
            $this->audit($r, 'rule.updated', ['rule_id' => $id, 'changes' => $data]);

            return $rule;
        });
    }

    public function pause(Request $r)
    {
        $data = $r->validate(['paused' => 'required|boolean']);

        return $this->mutate($r, function () use ($r, $data) {
            $u = User::findOrFail($r->user()->id);
            $u->copy_paused = $data['paused'];
            $u->save();
            $this->audit($r, 'copy.pause_changed', $data);

            return $u;
        });
    }

    public function event(Request $r, EventIngestor $ingestor)
    {
        $data = $r->validate([
            'event_id' => 'required|uuid', 'master_account_id' => 'required|integer',
            'position_ref' => 'required|string|max:64|regex:/^[A-Za-z0-9_-]+$/',
            'kind' => ['required', Rule::in(['open', 'close'])], 'side' => ['required', Rule::in(['buy', 'sell'])],
            'symbol' => ['required', Rule::in(['EURUSD', 'GBPUSD'])],
            'volume_micros' => 'required|integer|min:10000|max:100000000',
        ]);
        [$event, $created] = $ingestor->ingest($r->user()->id, $data);

        return response()->json(['event' => $event, 'replayed' => ! $created], $created ? 202 : 200);
    }

    public function executions(Request $r)
    {
        return CopyExecution::where('user_id', $r->user()->id)->with(['event', 'rule'])->orderByDesc('id')->cursorPaginate(50);
    }

    public function auditEntries(Request $r)
    {
        return AuditEntry::where('user_id', $r->user()->id)->orderByDesc('id')->cursorPaginate(50);
    }

    private function mutate(Request $r, \Closure $callback): mixed
    {
        return DB::transaction(function () use ($r, $callback) {
            User::whereKey($r->user()->id)->lockForUpdate()->firstOrFail();

            return $callback();
        }, 3);
    }

    private function audit(Request $r, string $action, array $context): void
    {
        AuditEntry::create(['user_id' => $r->user()->id, 'action' => $action, 'context' => $context]);
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['configuration' => $message]);
    }

    private function validateCopyEnvironment(TradingAccount $master, TradingAccount $follower, array $symbols): void
    {
        if ($master->mode === 'paper' && $follower->mode === 'paper') {
            return;
        }
        if ($master->mode === 'terminal_demo' && $follower->mode === 'terminal_demo') {
            foreach ([$master, $follower] as $account) {
                $link = TerminalLink::where('trading_account_id', $account->id)->with('snapshot')->first();
                if (! $link || $link->status === 'revoked' || ! $link->snapshot) {
                    $this->invalid('Collegare prima i due EA demo.');
                }
                foreach ($symbols as $symbol) {
                    if (! collect($link->snapshot->symbols)->contains('name', $symbol)) {
                        $this->invalid('Simbolo non disponibile su entrambi i terminali.');
                    }
                }
            }

            return;
        }
        if ($master->mode !== 'ctrader_demo' || $follower->mode !== 'ctrader_demo' || ! $master->ctrader_connection_id || $master->ctrader_connection_id !== $follower->ctrader_connection_id) {
            $this->invalid('Collegare conti dello stesso ambiente: paper oppure cTrader demo con la stessa autorizzazione.');
        }
        foreach ([$master, $follower] as $account) {
            if ($account->account_type !== 'HEDGED') {
                $this->invalid('La copia demo richiede conti cTrader hedged.');
            }
            foreach ($symbols as $symbol) {
                if (! CTraderSymbol::where('trading_account_id', $account->id)->where('name', $symbol)->where('enabled', true)->exists()) {
                    $this->invalid('Simbolo non disponibile su entrambi i conti demo. Sincronizzare i conti.');
                }
            }
        }
    }
}
