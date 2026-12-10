<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\CTraderConnection;
use App\Models\CTraderSymbol;
use App\Models\PaperPosition;
use App\Models\TerminalLink;
use App\Models\TradeEvent;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Services\EventIngestor;
use App\Trading\CopyRuleSettings;
use App\Trading\CTrader\CTraderSymbolMapping;
use App\Trading\MasterSources;
use App\Trading\RiskSettings;
use App\Trading\Terminal\NettingProof;
use App\Trading\Terminal\TerminalSymbolMapping;
use App\Trading\TradingEnvironment;
use Illuminate\Http\Exceptions\HttpResponseException;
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
            'features' => ['terminal_netting' => (bool) config('terminal.netting_enabled', false), 'ctrader_pending_orders' => (bool) config('ctrader.copy_pending_orders', false), 'trading_live' => config('trading.live_enabled') === true],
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
            ...$this->positionLimitRules(),
            ...$this->symbolExposureRules(),
            ...app(RiskSettings::class)->accountRules(),
        ]);
        $data['max_open_positions'] = isset($data['max_open_positions']) ? (int) $data['max_open_positions'] : null;
        $data['max_symbol_exposure_micros'] = isset($data['max_symbol_exposure_micros']) ? (int) $data['max_symbol_exposure_micros'] : null;
        $data['risk_limits'] = app(RiskSettings::class)->normalizeLimits($data['risk_limits'] ?? null);
        $account = $this->mutate($r, function () use ($r, $data) {
            if (TradingAccount::where('user_id', $r->user()->id)->count() >= 100) {
                $this->invalid('Limite MVP: 100 conti per utente.');
            }
            if (TradingAccount::where('user_id', $r->user()->id)->where('platform', $data['platform'])->where('broker', $data['broker'])->where('login', $data['login'])->exists()) {
                $this->invalid('Conto già registrato.');
            }
            $account = TradingAccount::create([...$data, 'user_id' => $r->user()->id]);
            $account->refresh();
            app(RiskSettings::class)->assertCurrency($data['risk_limits'], $account->currency);
            $this->audit($r, 'account.created', ['account_id' => $account->id, 'max_open_positions' => $data['max_open_positions'],
                'max_symbol_exposure_micros' => $data['max_symbol_exposure_micros']]);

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
            ...$this->positionLimitRules(),
            ...$this->symbolExposureRules(),
            ...app(RiskSettings::class)->accountRules(),
            ...$this->expectedVersionRules(),
        ]);
        $expectedVersion = isset($data['expected_version']) ? (int) $data['expected_version'] : null;
        unset($data['expected_version']);
        if (array_key_exists('risk_limits', $data)) {
            $data['risk_limits'] = app(RiskSettings::class)->normalizeLimits($data['risk_limits']);
        }
        if (array_key_exists('max_open_positions', $data) && $data['max_open_positions'] !== null) {
            $data['max_open_positions'] = (int) $data['max_open_positions'];
        }
        if (array_key_exists('max_symbol_exposure_micros', $data) && $data['max_symbol_exposure_micros'] !== null) {
            $data['max_symbol_exposure_micros'] = (int) $data['max_symbol_exposure_micros'];
        }

        return $this->mutate($r, function () use ($r, $id, $data, $expectedVersion) {
            $a = TradingAccount::where('user_id', $r->user()->id)->lockForUpdate()->findOrFail($id);
            $this->assertConfigurationVersion($a, $expectedVersion);
            if (array_key_exists('risk_limits', $data)) {
                app(RiskSettings::class)->assertCurrency($data['risk_limits'], $a->currency);
            }
            if (($data['max_order_micros'] ?? $a->max_order_micros) > ($data['max_exposure_micros'] ?? $a->max_exposure_micros)) {
                $this->invalid('Esposizione massima inferiore al limite per ordine.');
            }
            $a->fill($data)->forceFill(['config_version' => $a->config_version + 1])->save();
            $this->audit($r, 'account.updated', ['account_id' => $a->id, 'changes' => $data]);

            return $a;
        });
    }

    public function createRule(Request $r, Entitlements $entitlements)
    {
        $data = $r->validate([
            'master_account_id' => 'required|integer', 'follower_account_id' => 'required|integer|different:master_account_id',
            ...app(CopyRuleSettings::class)->rules(),
            ...app(RiskSettings::class)->policyRules(),
            ...$this->mappingRules(),
        ]);
        $data['opening_policy'] = app(CopyRuleSettings::class)->normalizeOpeningPolicy($data['opening_policy'] ?? null);
        $data['fixed_volume_micros'] = isset($data['fixed_volume_micros']) ? (int) $data['fixed_volume_micros'] : null;
        $data['risk_policy'] = app(RiskSettings::class)->normalizePolicy($data['risk_policy'] ?? null);
        app(RiskSettings::class)->assertCompatible($data['risk_policy'], $data['fixed_volume_micros']);
        $rule = $this->mutate($r, function () use ($r, $data, $entitlements) {
            $accounts = [];
            foreach (['master_account_id', 'follower_account_id'] as $key) {
                $accounts[] = TradingAccount::where('user_id', $r->user()->id)->findOrFail($data[$key]);
            }
            if (($data['symbol_mappings'] ?? []) !== [] && (! app(TradingEnvironment::class)->accountAllowed($accounts[0]) || ! app(TradingEnvironment::class)->accountAllowed($accounts[1], app(TradingEnvironment::class)->forAccount($accounts[0])))) {
                $this->invalid('Il mapping richiede due conti autorizzati dello stesso ambiente.');
            }
            $data['symbol_mappings'] = $this->normalizeMappings($data['symbol_mappings'] ?? []);
            $this->validateCopyEnvironment($accounts[0], $accounts[1], $data['symbols'], $data['symbol_mappings'] ?? []);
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
            $this->audit($r, 'rule.created', ['rule_id' => $rule->id, 'opening_policy' => $data['opening_policy'], 'fixed_volume_micros' => $data['fixed_volume_micros']]);

            return $rule;
        });

        return response()->json($rule, 201);
    }

    public function updateRule(Request $r, int $id, Entitlements $entitlements)
    {
        $data = $r->validate([
            'enabled' => 'sometimes|required|boolean',
            ...app(CopyRuleSettings::class)->rules(partial: true),
            ...app(RiskSettings::class)->policyRules(),
            ...$this->mappingRules(),
            ...$this->expectedVersionRules(),
        ]);
        $expectedVersion = isset($data['expected_version']) ? (int) $data['expected_version'] : null;
        unset($data['expected_version']);
        if (array_key_exists('opening_policy', $data)) {
            $data['opening_policy'] = app(CopyRuleSettings::class)->normalizeOpeningPolicy($data['opening_policy']);
        }
        if (array_key_exists('risk_policy', $data)) {
            $data['risk_policy'] = app(RiskSettings::class)->normalizePolicy($data['risk_policy']);
        }
        if (array_key_exists('fixed_volume_micros', $data) && $data['fixed_volume_micros'] !== null) {
            $data['fixed_volume_micros'] = (int) $data['fixed_volume_micros'];
        }

        return $this->mutate($r, function () use ($r, $id, $data, $entitlements, $expectedVersion) {
            $rule = CopyRule::where('user_id', $r->user()->id)->lockForUpdate()->findOrFail($id);
            $this->assertConfigurationVersion($rule, $expectedVersion);
            app(RiskSettings::class)->assertCompatible(
                array_key_exists('risk_policy', $data) ? $data['risk_policy'] : $rule->risk_policy,
                array_key_exists('fixed_volume_micros', $data) ? $data['fixed_volume_micros'] : $rule->fixed_volume_micros);
            $master = TradingAccount::where('user_id', $r->user()->id)->findOrFail($rule->master_account_id);
            $follower = TradingAccount::where('user_id', $r->user()->id)->findOrFail($rule->follower_account_id);
            if (array_key_exists('symbol_mappings', $data)) {
                if ($data['symbol_mappings'] !== [] && (! app(TradingEnvironment::class)->accountAllowed($master) || ! app(TradingEnvironment::class)->accountAllowed($follower, app(TradingEnvironment::class)->forAccount($master)))) {
                    $this->invalid('Il mapping richiede due conti autorizzati dello stesso ambiente.');
                }
                $data['symbol_mappings'] = $this->normalizeMappings($data['symbol_mappings']);
                if ($data['symbol_mappings'] !== $this->normalizeMappings($rule->symbol_mappings ?? [])
                    && (app(TerminalSymbolMapping::class)->locked($rule) || app(CTraderSymbolMapping::class)->locked($rule))) {
                    throw ValidationException::withMessages(['symbol_mappings' => 'Chiudi le copie e risolvi i comandi in corso prima di cambiare i simboli.']);
                }
            }
            if (($data['enabled'] ?? false) && ! $rule->enabled && ! $entitlements->canEnableRule($r->user()->id, $rule->id)) {
                throw ValidationException::withMessages(['plan' => 'Il piano non consente altre coppie master/follower attive. Disattiva una regola o cambia piano.']);
            }
            if (($data['enabled'] ?? null) !== false || array_diff(array_keys($data), ['enabled']) !== []) {
                $this->validateCopyEnvironment($master, $follower, $data['symbols'] ?? $rule->symbols,
                    array_key_exists('symbol_mappings', $data) ? ($data['symbol_mappings'] ?? []) : ($rule->symbol_mappings ?? []));
            }
            $rule->fill($data)->forceFill(['config_version' => $rule->config_version + 1])->save();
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
            'symbol' => ['required', 'string', 'regex:/^[A-Za-z0-9_.#-]{1,40}$/D'],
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

    private function assertConfigurationVersion(TradingAccount|CopyRule $configuration, ?int $expectedVersion): void
    {
        if ($configuration->config_version >= 4294967295) {
            throw new HttpResponseException(response()->json([
                'message' => 'Il limite delle versioni di questa configurazione è stato raggiunto. Contatta l’assistenza.',
                'code' => 'configuration_version_exhausted',
            ], 409, ['Cache-Control' => 'private, no-store']));
        }
        if ($expectedVersion !== null && $expectedVersion !== $configuration->config_version) {
            throw new HttpResponseException(response()->json([
                'message' => 'La configurazione è cambiata. Ricarica i dati prima di salvare nuovamente.',
                'code' => 'configuration_conflict',
            ], 409, ['Cache-Control' => 'private, no-store']));
        }
    }

    /** @return array<string, mixed> */
    private function expectedVersionRules(): array
    {
        return ['expected_version' => ['bail', 'sometimes', 'required', 'integer', 'min:0', 'max:4294967295',
            function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_bool($value) || is_float($value)) {
                    $fail('La versione attesa deve essere un numero intero valido.');
                }
            }]];
    }

    /** @return array<string, mixed> */
    private function positionLimitRules(): array
    {
        return ['max_open_positions' => ['bail', 'sometimes', 'nullable', 'integer', 'min:1', 'max:200',
            function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_bool($value) || is_float($value)) {
                    $fail('Il limite delle posizioni deve essere un numero intero da 1 a 200.');
                }
            }]];
    }

    /** @return array<string, mixed> */
    private function symbolExposureRules(): array
    {
        return ['max_symbol_exposure_micros' => ['bail', 'sometimes', 'nullable', 'integer', 'min:10000', 'max:1000000000',
            function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_bool($value) || is_float($value)) {
                    $fail('Il limite per simbolo deve essere un numero intero di micro-lotti da 10000 a 1000000000.');
                }
            }]];
    }

    /** @return array<string, mixed> */
    private function mappingRules(): array
    {
        return app(CopyRuleSettings::class)->mappingRules();
    }

    private function normalizeMappings(array $mappings): ?array
    {
        $helper = app(TerminalSymbolMapping::class);
        foreach ($mappings as $canonical => $pair) {
            if (! is_string($canonical) || ! $helper->validName($pair['master'], $canonical) || ! $helper->validName($pair['follower'], $canonical)) {
                throw ValidationException::withMessages(['symbol_mappings' => 'Usa identificatori e nomi broker esatti presenti nei cataloghi dei conti.']);
            }
            if ($pair['master'] === $canonical && $pair['follower'] === $canonical) {
                unset($mappings[$canonical]);
            } else {
                $mappings[$canonical] = ['master' => $pair['master'], 'follower' => $pair['follower']];
            }
        }
        ksort($mappings);

        return $mappings === [] ? null : $mappings;
    }

    private function validateCopyEnvironment(TradingAccount $master, TradingAccount $follower, array $symbols, array $mappings = []): void
    {
        $environments = app(TradingEnvironment::class);
        if ($master->mode !== 'paper' || $follower->mode !== 'paper') {
            $environment = $environments->forAccount($master);
            if ($environment === null || ! $environments->accountAllowed($follower, $environment)) {
                $this->invalid('Usa conti dello stesso ambiente autorizzato. Il trading live richiede l’attivazione sul server.');
            }
            foreach ([$master, $follower] as $account) {
                if (str_starts_with($account->mode, 'terminal_') && ! in_array($account->platform, ['mt4', 'mt5'], true)) {
                    $this->invalid('Piattaforma del terminale non compatibile.');
                }
                if (str_starts_with($account->mode, 'ctrader_') && ($account->platform !== 'ctrader'
                    || ! CTraderConnection::whereKey($account->ctrader_connection_id)->where('user_id', $account->user_id)->where('environment', $environment)->where('status', '!=', 'revoked')->exists())) {
                    $this->invalid('Collegamento cTrader non autorizzato per questo ambiente.');
                }
            }
        }
        $nettingFollower = false;
        if ($follower->account_type === 'NETTED') {
            if (! config('terminal.netting_enabled', false) || ! in_array($follower->mode, ['terminal_demo', 'terminal_live'], true) || $follower->platform !== 'mt5') {
                $this->invalid('Il follower netting richiede MT5 e l’attivazione del modulo sul server.');
            }
            $link = TerminalLink::where('user_id', $follower->user_id)->where('trading_account_id', $follower->id)->with(['account', 'snapshot'])->first();
            if (! $link || app(NettingProof::class)->data($link) === null || ! ($link->snapshot->account_state['trade_allowed'] ?? false)) {
                $this->invalid('Aggiorna l’EA MT5, abilita EnableNettingFollower e verifica la connessione e lo storico del conto demo.');
            }
            $nettingFollower = true;
        }
        if ($master->mode === 'paper' && $follower->mode === 'paper') {
            return;
        }
        if ($master->mode !== $follower->mode && $environments->accountAllowed($master) && $environments->accountAllowed($follower, $environments->forAccount($master))) {
            $sources = app(MasterSources::class);
            $source = $sources->terminal($master);
            $target = $sources->terminal($follower);
            if ($source === null || $target === null || (! ($target['account_state']['hedged'] ?? false) && ! $nettingFollower)) {
                $this->invalid('Collegare conti demo con follower hedged e snapshot aggiornati.');
            }
            $helper = app(TerminalSymbolMapping::class);
            $configuration = new CopyRule(['symbol_mappings' => $mappings]);
            foreach (array_unique([...$symbols, ...array_keys($mappings)]) as $canonical) {
                $pair = $helper->pair($configuration, $canonical);
                $sourceSpecs = array_values(array_filter($source['symbols'], fn (array $spec): bool => ($spec['name'] ?? null) === $pair['master']));
                $targetSpecs = array_values(array_filter($target['symbols'], fn (array $spec): bool => ($spec['name'] ?? null) === $pair['follower']));
                if (count($sourceSpecs) !== 1 || count($targetSpecs) !== 1 || ! $helper->compatible($sourceSpecs[0], $targetSpecs[0], $canonical, $pair['master'], $pair['follower'])) {
                    throw ValidationException::withMessages(['symbol_mappings' => 'Strumenti non compatibili fra i cataloghi dei due broker.']);
                }
            }

            return;
        }
        if (in_array($master->mode, ['terminal_demo', 'terminal_live'], true) && $master->mode === $follower->mode) {
            $links = [];
            foreach ([$master, $follower] as $account) {
                $link = TerminalLink::where('user_id', $account->user_id)->where('trading_account_id', $account->id)->with('snapshot')->first();
                if (! $link || $link->status === 'revoked' || ! $link->snapshot) {
                    $this->invalid('Collegare prima i due EA demo.');
                }
                $links[] = $link;
            }
            $helper = app(TerminalSymbolMapping::class);
            $configuration = new CopyRule(['symbol_mappings' => $mappings]);
            foreach (array_unique([...$symbols, ...array_keys($mappings)]) as $canonical) {
                $pair = $helper->pair($configuration, $canonical);
                $sourceSpec = collect($links[0]->snapshot->symbols)->first(fn (array $spec): bool => ($spec['name'] ?? null) === $pair['master']);
                $targetSpec = collect($links[1]->snapshot->symbols)->first(fn (array $spec): bool => ($spec['name'] ?? null) === $pair['follower']);
                if (! $sourceSpec || ! $targetSpec || ! $helper->compatible($sourceSpec, $targetSpec, $canonical, $pair['master'], $pair['follower'])) {
                    throw ValidationException::withMessages(['symbol_mappings' => 'Simboli non disponibili o non compatibili: verifica valute, contratto e precisione e aggiorna gli EA.']);
                }
            }

            return;
        }
        if (! in_array($master->mode, ['ctrader_demo', 'ctrader_live'], true) || $master->mode !== $follower->mode || ! $master->ctrader_connection_id || $master->ctrader_connection_id !== $follower->ctrader_connection_id) {
            $this->invalid('Collegare conti dello stesso ambiente: paper oppure cTrader demo con la stessa autorizzazione.');
        }
        foreach ([$master, $follower] as $account) {
            if (! in_array($account->account_type, $account->id === $master->id ? ['HEDGED', 'NETTED'] : ['HEDGED'], true)) {
                $this->invalid('La copia demo richiede un follower cTrader hedged.');
            }
        }
        $helper = app(CTraderSymbolMapping::class);
        $configuration = new CopyRule(['symbol_mappings' => $mappings]);
        $catalog = CTraderSymbol::whereIn('trading_account_id', [$master->id, $follower->id])->get()->groupBy('trading_account_id');
        foreach (array_unique([...$symbols, ...array_keys($mappings)]) as $canonical) {
            $pair = $helper->pair($configuration, $canonical);
            $source = $catalog->get($master->id, collect())->first(fn (CTraderSymbol $symbol): bool => $symbol->name === $pair['master']);
            $target = $catalog->get($follower->id, collect())->first(fn (CTraderSymbol $symbol): bool => $symbol->name === $pair['follower']);
            if (! $source || ! $target || ! $helper->compatible($source, $target, $canonical)) {
                throw ValidationException::withMessages(['symbol_mappings' => 'Simboli cTrader non disponibili o non compatibili. Ferma il worker e sincronizza i conti prima di scegliere gli alias.']);
            }
        }
    }
}
