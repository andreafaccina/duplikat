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
use App\Services\FinancialLedger;
use App\Trading\CTrader\ConnectionMaintenance;
use App\Trading\TradingEnvironment;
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
        $environment = $this->environment($request, false);
        $accounts = TradingAccount::where('user_id', $userId)->where('mode', 'ctrader_'.$environment)->orderBy('id')->limit(100)->get();
        $symbols = CTraderSymbol::whereIn('trading_account_id', $accounts->modelKeys())->where('enabled', true)->orderBy('name')
            ->select('trading_account_id', 'broker_symbol_id', 'name')->get()->groupBy('trading_account_id');
        foreach ($accounts as $account) {
            $account->setAttribute('symbols', $symbols->get($account->id, collect()));
        }

        return response()->json([
            'configured' => $oauth->configured(),
            'connection' => CTraderConnection::where('user_id', $userId)->where('environment', $environment)->first(),
            'environment' => $environment, 'live_enabled' => app(TradingEnvironment::class)->enabled('live'),
            'accounts' => $accounts,
            'copies' => CTraderCopy::where('user_id', $userId)->whereHas('rule', fn ($query) => $query->whereIn('follower_account_id', $accounts->modelKeys()))->with('rule')->latest('id')->limit(100)->get(),
            'commands' => CTraderCommand::where('user_id', $userId)->whereIn('ctrader_connection_id', CTraderConnection::where('user_id', $userId)->where('environment', $environment)->select('id'))->with('copy.rule')->latest('id')->limit(50)->get()->makeHidden('payload'),
        ]);
    }

    public function redirect(Request $request, CTraderOAuth $oauth): RedirectResponse
    {
        return redirect()->away($oauth->authorizationUrl($request));
    }

    public function callback(Request $request, CTraderOAuth $oauth): RedirectResponse
    {
        $connection = $oauth->complete($request);

        $response = redirect('/?ctrader=authorized'.($connection->environment === 'live' ? '&ctrader_environment=live' : ''));
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    public function sync(Request $request, CTraderOAuth $oauth): JsonResponse
    {
        $connection = $this->connection($request);
        if (in_array($connection->maintenance_state, ['requested', 'running'], true) || $connection->lease_owner && $connection->lease_expires_at?->isFuture()) {
            return response()->json(app(ConnectionMaintenance::class)->request($connection), 202);
        }

        return response()->json($oauth->synchronize($connection));
    }

    public function disconnect(Request $request, CTraderOAuth $oauth): Response
    {
        $connection = $this->connection($request, false);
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

    public function maintenance(Request $request, ConnectionMaintenance $maintenance): JsonResponse
    {
        return response()->json($maintenance->request($this->connection($request)), 202);
    }

    public function financialSync(Request $request): JsonResponse
    {
        $data = $request->validate(['account_id' => ['required', 'integer', 'min:1'], 'from' => ['nullable', 'string', 'max:40'], 'to' => ['nullable', 'string', 'max:40']]);
        $account = TradingAccount::where('user_id', $request->user()->id)->where('platform', 'ctrader')->findOrFail($data['account_id']);
        abort_unless(app(TradingEnvironment::class)->accountAllowed($account), 422, 'Ambiente di trading disabilitato.');
        $connection = CTraderConnection::where('user_id', $request->user()->id)->where('status', '!=', 'revoked')->find($account->ctrader_connection_id);
        abort_unless($connection && app(TradingEnvironment::class)->accountAllowed($account, $connection->environment ?? 'demo') && $connection->access_token, 409, 'Ricollegare cTrader prima di importare lo storico.');
        try {
            $to = isset($data['to']) ? FinancialLedger::timestamp($data['to']) : now()->subMinute()->getTimestampMs();
            $from = isset($data['from']) ? FinancialLedger::timestamp($data['from']) : $to - 86400000;
        } catch (\Throwable) {
            throw ValidationException::withMessages(['from' => 'Usare date UTC valide.']);
        }
        if ($from < 0 || $to < $from || $to - $from > 86400000 || $to > now()->subMinute()->getTimestampMs()) {
            throw ValidationException::withMessages(['from' => 'Selezionare al massimo 24 ore concluse da almeno un minuto.']);
        }
        DB::transaction(function () use ($account, $from, $to, $request): void {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            DB::table('ctrader_financial_cursors')->where('trading_account_id', $account->id)->delete();
            DB::table('ctrader_financial_cursors')->insert(['trading_account_id' => $account->id, 'ctrader_connection_id' => $account->ctrader_connection_id,
                'from_ms' => $from, 'to_ms' => $to, 'stage' => 'trader', 'windows' => '[]', 'context' => '{}', 'complete' => true, 'reason' => 'complete', 'rescan_at' => now()->addDay(), 'updated_at' => now()]);
        }, 3);

        return response()->json(['account_id' => $account->id, 'state' => 'requested'], 202);
    }

    private function environment(Request $request, bool $requireEnabled = true): string
    {
        $environment = $request->input('environment', 'demo');
        abort_unless(is_string($environment) && in_array($environment, ['demo', 'live'], true)
            && (! $requireEnabled || app(TradingEnvironment::class)->enabled($environment)), 422, 'Ambiente cTrader disabilitato.');

        return $environment;
    }

    private function connection(Request $request, bool $requireEnabled = true): CTraderConnection
    {
        return CTraderConnection::where('user_id', $request->user()->id)->where('environment',$this->environment($request, $requireEnabled))->firstOrFail();
    }
}
