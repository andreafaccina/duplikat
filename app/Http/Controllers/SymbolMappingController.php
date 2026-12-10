<?php

namespace App\Http\Controllers;

use App\Models\CopyRule;
use App\Models\CTraderConnection;
use App\Models\CTraderSymbol;
use App\Models\TerminalLink;
use App\Models\TradingAccount;
use App\Trading\CTrader\CTraderSymbolMapping;
use App\Trading\MasterSources;
use App\Trading\Terminal\TerminalSymbolMapping;
use App\Trading\TradingEnvironment;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SymbolMappingController extends Controller
{
    public function index(Request $request, TerminalSymbolMapping $mapping, CTraderSymbolMapping $ctraderMapping, MasterSources $sources): JsonResponse
    {
        $data = $request->validate(['master_account_id' => 'required|integer|min:1', 'follower_account_id' => 'required|integer|min:1|different:master_account_id']);
        if ((int) $data['master_account_id'] === (int) $data['follower_account_id']) {
            throw ValidationException::withMessages(['follower_account_id' => 'Scegli due conti distinti.']);
        }
        $master = TradingAccount::where('user_id', $request->user()->id)->findOrFail($data['master_account_id']);
        $follower = TradingAccount::where('user_id', $request->user()->id)->findOrFail($data['follower_account_id']);
        $environments = app(TradingEnvironment::class);
        $environment = $environments->forAccount($master);
        $native = str_starts_with($master->mode, 'ctrader_') && $master->mode === $follower->mode;
        if ($environment === null || ! $environments->accountAllowed($follower, $environment)
            || ($native && (! $master->ctrader_connection_id || $master->ctrader_connection_id !== $follower->ctrader_connection_id))) {
            return $this->response(false, [], false);
        }
        $catalogs = [];
        foreach ([$master, $follower] as $account) {
            if (str_starts_with($account->mode, 'ctrader_')) {
                if (! in_array($account->account_type, $account->id === $master->id ? ['HEDGED', 'NETTED'] : ['HEDGED'], true)
                    || ! CTraderConnection::where('user_id', $request->user()->id)->whereKey($account->ctrader_connection_id)->where('environment', $environment)->where('status', '!=', 'revoked')->exists()) {
                    return $this->response(false, [], false);
                }
                $catalog = CTraderSymbol::where('trading_account_id', $account->id)->orderBy('name')->limit(1000)
                    ->get(['id', 'trading_account_id', 'broker_symbol_id', 'name', 'lot_size', 'min_volume', 'max_volume', 'step_volume', 'digits', 'base_currency', 'quote_currency', 'enabled', 'details_at']);
                $catalogs[] = $native ? $catalog->all() : $catalog->filter(fn (CTraderSymbol $symbol): bool => $symbol->enabled && $symbol->lot_size > 0
                    && $symbol->details_at?->betweenIncluded(now()->subSeconds((int) config('ctrader.symbol_max_age_seconds', 86400)), now()))
                    ->map(fn (CTraderSymbol $symbol): array => $sources->terminalSpec($symbol))->all();
            } else {
                $link = TerminalLink::where('user_id', $request->user()->id)->where('trading_account_id', $account->id)->where('status', '!=', 'revoked')
                    ->with('snapshot:id,terminal_link_id,symbols,observed_at')->first(['id']);
                $catalogs[] = $link?->snapshot?->observed_at?->betweenIncluded(now()->subSeconds(30), now()) ? $link->snapshot->symbols : [];
            }
        }
        $canonicals = ['EURUSD', 'GBPUSD'];
        foreach ($catalogs[0] as $spec) {
            $canonical = $native ? $ctraderMapping->canonical($spec) : $mapping->canonical($spec);
            if ($canonical !== null) {
                $canonicals[] = $canonical;
            }
        }
        $canonicals = array_unique($canonicals);
        sort($canonicals, SORT_STRING);
        $symbols = [];
        foreach ($canonicals as $canonical) {
            $sides = [];
            foreach ([0 => 'master_symbols', 1 => 'follower_symbols'] as $side => $key) {
                $sides[$key] = array_values(array_filter($catalogs[$side], function ($spec) use ($native, $ctraderMapping, $mapping, $canonical, $side): bool {
                    if ($side === 0 && ($native ? $ctraderMapping->canonical($spec) : $mapping->canonical($spec)) !== $canonical) {
                        return false;
                    }

                    return $native ? $ctraderMapping->compatible($spec, $spec, $canonical) : $mapping->compatible($spec, $spec, $canonical, $spec['name'], $spec['name']);
                }));
            }
            $pairs = [];
            foreach ($sides['master_symbols'] as $source) {
                foreach ($sides['follower_symbols'] as $target) {
                    if ($native ? $ctraderMapping->compatible($source, $target, $canonical)
                        : $mapping->compatible($source, $target, $canonical, $source['name'], $target['name'])) {
                        $pairs[] = ['master' => $native ? $source->name : $source['name'], 'follower' => $native ? $target->name : $target['name']];
                    }
                }
            }
            $symbols[] = ['canonical' => $canonical, 'master_symbols' => array_map(fn ($spec): array => $this->specification($spec), $sides['master_symbols']),
                'follower_symbols' => array_map(fn ($spec): array => $this->specification($spec), $sides['follower_symbols']), 'compatible_pairs' => $pairs];
        }
        $rule = CopyRule::where('user_id', $request->user()->id)->where('master_account_id', $master->id)->where('follower_account_id', $follower->id)->first();

        return $this->response(true, $symbols, $rule !== null && ($mapping->locked($rule) || $ctraderMapping->locked($rule)));
    }

    private function specification(array|CTraderSymbol $spec): array
    {
        if ($spec instanceof CTraderSymbol) {
            return ['name' => $spec->name, 'base_currency' => $spec->base_currency, 'quote_currency' => $spec->quote_currency,
                'contract_size' => (string) BigDecimal::ofUnscaledValue($spec->lot_size, 2), 'digits' => $spec->digits, 'isin' => null, 'expiration_at' => null];
        }

        return ['name' => $spec['name'], 'base_currency' => $spec['base_currency'] ?? null, 'quote_currency' => $spec['quote_currency'] ?? null,
            'contract_size' => $spec['contract_size'], 'digits' => $spec['digits'], 'isin' => $spec['isin'] ?? null, 'expiration_at' => $spec['expiration_at'] ?? null];
    }

    private function response(bool $supported, array $symbols, bool $locked): JsonResponse
    {
        return response()->json(['supported' => $supported, 'symbols' => $symbols, 'mapping_locked' => $locked], headers: ['Cache-Control' => 'no-store, private']);
    }
}
