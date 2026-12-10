<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Models\TerminalCommand;
use App\Models\TerminalCopy;
use App\Models\TerminalLink;
use App\Models\TradingAccount;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class TerminalController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $links = TerminalLink::where('user_id', $request->user()->id)->with(['account', 'snapshot'])->orderBy('id')->limit(100)->get();
        foreach ($links as $link) {
            $link->setAttribute('continuity_ok', $link->snapshot?->continuity_ok);
            $link->setAttribute('trade_allowed', $link->snapshot?->account_state['trade_allowed'] ?? null);
            $link->unsetRelation('snapshot');
        }

        $commands = TerminalCommand::where('user_id', $request->user()->id)->latest('id')->limit(50)->get()->makeHidden('payload');
        foreach ($commands as $command) {
            $command->setAttribute('queue_wait_ms', $command->queued_at_ms !== null && $command->dispatched_at_ms !== null ? max(0, $command->dispatched_at_ms - $command->queued_at_ms) : null);
            $command->setAttribute('confirmation_ms', $command->dispatched_at_ms !== null && $command->confirmed_at_ms !== null ? max(0, $command->confirmed_at_ms - $command->dispatched_at_ms) : null);
        }

        return response()->json([
            'configured' => true,
            'links' => $links,
            'copies' => TerminalCopy::where('user_id', $request->user()->id)->with('rule')->latest('id')->limit(100)->get(),
            'commands' => $commands,
        ])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:80', 'platform' => 'required|in:mt4,mt5',
            'login' => ['required', 'string', 'regex:/^[1-9][0-9]{0,19}$/D'], 'server' => 'required|string|max:80',
            'max_order_micros' => 'required|integer|min:10000|max:100000000',
            'max_exposure_micros' => 'required|integer|min:10000|max:1000000000|gte:max_order_micros',
        ]);

        return DB::transaction(function () use ($request, $data): JsonResponse {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            if (TerminalLink::where('platform', $data['platform'])->where('login', $data['login'])->where('server', $data['server'])->exists()) {
                throw ValidationException::withMessages(['login' => 'Identità terminale già registrata. Usa il collegamento esistente o rigenera il token.']);
            }
            if (TradingAccount::where('user_id', $request->user()->id)->count() >= 100) {
                throw ValidationException::withMessages(['name' => 'Limite MVP: 100 conti.']);
            }
            if (TradingAccount::where('user_id', $request->user()->id)->where('platform', $data['platform'])->where('login', $data['login'])->where('broker', $data['server'])->exists()) {
                throw ValidationException::withMessages(['login' => 'Esiste già un conto con la stessa identità.']);
            }
            $account = TradingAccount::create([
                'user_id' => $request->user()->id, 'name' => $data['name'], 'platform' => $data['platform'], 'login' => $data['login'],
                'broker' => $data['server'], 'mode' => 'terminal_pending', 'account_type' => 'HEDGED',
                'max_order_micros' => $data['max_order_micros'], 'max_exposure_micros' => $data['max_exposure_micros'],
            ]);
            $token = 'dt_'.bin2hex(random_bytes(32));
            $link = TerminalLink::create(['user_id' => $request->user()->id, 'trading_account_id' => $account->id,
                'platform' => $data['platform'], 'login' => $data['login'], 'server' => $data['server'], 'token_hash' => hash('sha256', $token)]);
            AuditEntry::create(['user_id' => $request->user()->id, 'action' => 'terminal.created', 'context' => ['link_id' => $link->id]]);

            return response()->json(['link' => $link->refresh()->load('account'), 'agent_token' => $token], 201)->header('Cache-Control', 'no-store');
        }, 3);
    }

    public function rotate(Request $request, int $id): JsonResponse
    {
        return DB::transaction(function () use ($request, $id): JsonResponse {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $link = TerminalLink::where('user_id', $request->user()->id)->findOrFail($id);
            $token = 'dt_'.bin2hex(random_bytes(32));
            $this->stopCommands($link);
            $link->update(['token_hash' => hash('sha256', $token), 'status' => 'waiting', 'session_id' => null,
                'last_sequence' => 0, 'last_response' => null, 'last_request_hash' => null, 'lease_expires_at' => null]);
            $link->account->update(['mode' => 'terminal_pending']);
            AuditEntry::create(['user_id' => $link->user_id, 'action' => 'terminal.token_rotated', 'context' => ['link_id' => $link->id]]);

            return response()->json(['link' => $link->load('account'), 'agent_token' => $token])->header('Cache-Control', 'no-store');
        }, 3);
    }

    public function destroy(Request $request, int $id): Response
    {
        return DB::transaction(function () use ($request, $id): Response {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $link = TerminalLink::where('user_id', $request->user()->id)->findOrFail($id);
            $this->stopCommands($link);
            $link->update(['status' => 'revoked', 'session_id' => null, 'lease_expires_at' => null, 'last_response' => null]);
            AuditEntry::create(['user_id' => $link->user_id, 'action' => 'terminal.revoked', 'context' => ['link_id' => $link->id]]);

            return response()->noContent();
        }, 3);
    }

    public function retry(Request $request, int $id): JsonResponse
    {
        return DB::transaction(function () use ($request, $id): JsonResponse {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $command = TerminalCommand::where('user_id', $request->user()->id)->findOrFail($id);
            abort_unless($command->status === 'rejected' && in_array($command->kind, ['close', 'amend'], true), 422, 'Solo rifiuti noti di chiusure/modifiche possono essere rivalutati.');
            abort_if(TerminalLink::findOrFail($command->terminal_link_id)->status === 'revoked', 422, 'Ricollegare prima il terminale.');
            $command->update(['status' => 'retry_requested']);
            AuditEntry::create(['user_id' => $request->user()->id, 'action' => 'terminal.retry_requested', 'context' => ['command_id' => $command->command_id]]);

            return response()->json($command->makeHidden('payload'), 202);
        }, 3);
    }

    public function download(string $platform): BinaryFileResponse
    {
        $file = match ($platform) {
            'mt4' => resource_path('terminal/mt4/DuplikatMT4.mq4'),
            'mt5' => resource_path('terminal/mt5/DuplikatMT5.mq5'),
            'common' => resource_path('terminal/common/DuplikatBridge.mqh'),
            'events' => resource_path('terminal/common/DuplikatEvents.mqh'),
            'risk' => resource_path('terminal/common/DuplikatRisk.mqh'),
            'netting' => resource_path('terminal/common/DuplikatNetting.mqh'),
            'history-mt4' => resource_path('terminal/mt4/DuplikatHistoryMT4.mq4'),
            'history-mt5' => resource_path('terminal/mt5/DuplikatHistoryMT5.mq5'),
            'financial-common' => resource_path('terminal/common/DuplikatFinancial.mqh'),
            default => abort(404),
        };
        abort_unless(is_file($file), 404);

        return response()->download($file);
    }

    private function stopCommands(TerminalLink $link): void
    {
        TerminalCommand::where('terminal_link_id', $link->id)->where('status', 'queued')->update(['status' => 'cancelled', 'finished_at' => now()]);
        TerminalCommand::where('terminal_link_id', $link->id)->where('status', 'dispatched')->update(['status' => 'unknown', 'error_code' => 'agent_authorization_changed']);
    }
}
