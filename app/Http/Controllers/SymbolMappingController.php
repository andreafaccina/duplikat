<?php

namespace App\Http\Controllers;

use App\Models\CopyRule;
use App\Models\TerminalLink;
use App\Models\TradingAccount;
use App\Trading\Terminal\TerminalSymbolMapping;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SymbolMappingController extends Controller
{
    public function index(Request $request, TerminalSymbolMapping $mapping): JsonResponse
    {
        $data = $request->validate(['master_account_id' => 'required|integer', 'follower_account_id' => 'required|integer|different:master_account_id']);
        $master = TradingAccount::where('user_id', $request->user()->id)->findOrFail($data['master_account_id']);
        $follower = TradingAccount::where('user_id', $request->user()->id)->findOrFail($data['follower_account_id']);
        if ($master->mode !== 'terminal_demo' || $follower->mode !== 'terminal_demo') {
            return response()->json(['supported' => false, 'symbols' => [], 'mapping_locked' => false]);
        }
        $links = TerminalLink::where('user_id', $request->user()->id)->whereIn('trading_account_id', [$master->id, $follower->id])
            ->where('status', '!=', 'revoked')->with('snapshot:id,terminal_link_id,symbols')->get(['id', 'trading_account_id'])->keyBy('trading_account_id');
        $symbols = [];
        foreach (['EURUSD', 'GBPUSD'] as $canonical) {
            $sides = [];
            foreach (['master_symbols' => $master, 'follower_symbols' => $follower] as $key => $account) {
                $sides[$key] = collect($links->get($account->id)?->snapshot?->symbols ?? [])
                    ->filter(fn (array $spec): bool => $mapping->compatible($spec, $spec, $canonical, $spec['name'], $spec['name']))
                    ->map(fn (array $spec): array => ['name' => $spec['name'], 'base_currency' => $spec['base_currency'] ?? null,
                        'quote_currency' => $spec['quote_currency'] ?? null, 'contract_size' => $spec['contract_size'], 'digits' => $spec['digits']])->values()->all();
            }
            $symbols[] = ['canonical' => $canonical, ...$sides];
        }
        $rule = CopyRule::where('user_id', $request->user()->id)->where('master_account_id', $master->id)->where('follower_account_id', $follower->id)->first();

        return response()->json(['supported' => true, 'symbols' => $symbols, 'mapping_locked' => $rule && $mapping->locked($rule)]);
    }
}
