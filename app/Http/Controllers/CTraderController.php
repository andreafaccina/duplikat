<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Models\CTraderCommand;
use App\Models\CTraderConnection;
use App\Models\CTraderCopy;
use App\Models\CTraderSymbol;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\CTraderOAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CTraderController extends Controller
{
    public function status(Request $request, CTraderOAuth $oauth): JsonResponse
    {
        $userId = $request->user()->id;
        $accounts = TradingAccount::where('user_id', $userId)->where('mode', 'ctrader_demo')->orderBy('id')->limit(100)->get();
        $symbols = CTraderSymbol::whereIn('trading_account_id', $accounts->modelKeys())->where('enabled', true)->orderBy('name')
            ->select('trading_account_id', 'broker_symbol_id', 'name')->get()->groupBy('trading_account_id');
        foreach ($accounts as $account) {
            $account->setAttribute('symbols', $symbols->get($account->id, collect()));
        }

        return response()->json([
            'configured' => $oauth->configured(),
            'connection' => CTraderConnection::where('user_id', $userId)->first(),
            'accounts' => $accounts,
            'copies' => CTraderCopy::where('user_id', $userId)->with('rule')->latest('id')->limit(100)->get(),
            'commands' => CTraderCommand::where('user_id', $userId)->with('copy.rule')->latest('id')->limit(50)->get()->makeHidden('payload'),
        ]);
    }

    public function redirect(Request $request, CTraderOAuth $oauth): RedirectResponse
    {
        return redirect()->away($oauth->authorizationUrl($request));
    }

    public function callback(Request $request, CTraderOAuth $oauth): RedirectResponse
    {
        $oauth->complete($request);

        $response = redirect('/?ctrader=authorized');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    public function sync(Request $request, CTraderOAuth $oauth): JsonResponse
    {
        $connection = CTraderConnection::where('user_id', $request->user()->id)->firstOrFail();

        return response()->json($oauth->synchronize($connection));
    }

    public function disconnect(Request $request, CTraderOAuth $oauth): Response
    {
        $connection = CTraderConnection::where('user_id', $request->user()->id)->firstOrFail();
        $oauth->disconnect($connection);

        return response()->noContent();
    }

    public function retry(Request $request, int $id): JsonResponse
    {
        $command = DB::transaction(function () use ($request, $id): CTraderCommand {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $command = CTraderCommand::where('user_id', $request->user()->id)->findOrFail($id);
            if ($command->status !== 'rejected' || ! in_array($command->kind, ['close', 'amend'], true)) {
                throw ValidationException::withMessages(['command' => 'Si possono rivalutare solo chiusure o modifiche rifiutate dal broker. Gli esiti incerti richiedono riconciliazione.']);
            }
            $connection = CTraderConnection::where('user_id', $request->user()->id)->findOrFail($command->ctrader_connection_id);
            if ($connection->status === 'revoked' || ! $connection->access_token || ! $connection->refresh_token) {
                throw ValidationException::withMessages(['command' => 'Ricollega cTrader prima di richiedere una nuova valutazione.']);
            }
            $command->update(['status' => 'retry_requested']);
            AuditEntry::create(['user_id' => $request->user()->id, 'action' => 'ctrader.retry_requested', 'context' => ['command_id' => $command->command_id, 'kind' => $command->kind, 'error_code' => $command->error_code]]);

            return $command;
        }, 3);

        return response()->json($command->makeHidden('payload'), 202);
    }
}
