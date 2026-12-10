<?php

namespace App\Services;

use App\Models\TerminalLink;
use App\Models\User;
use App\Trading\TradingEnvironment;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TerminalFinancialHistory
{
    public function __construct(private FinancialLedger $ledger) {}

    public function plan(TerminalLink $authenticated, array $data): string
    {
        return $this->authenticated($authenticated, $data, function (TerminalLink $link, string $key): string {
            $zone = $this->timezone($link);
            if ($zone === null) {
                $this->ledger->coverage($link->account, $link->platform, $this->beginning()->toIso8601String(), now('UTC')->toIso8601String(), false, 'timezone_unavailable');

                return "WAIT|timezone_unavailable\n";
            }
            $state = Cache::get($key);
            if (is_array($state) && ($state['zone'] ?? null) !== $zone->getName()) {
                $state = null;
            }
            if (is_array($state) && ($state['awaiting'] ?? false)) {
                return $this->line($state);
            }
            if (is_array($state) && ($state['next_poll'] ?? 0) > now()->timestamp) {
                return "WAIT|cooldown\n";
            }
            $cutoff = CarbonImmutable::now('UTC')->subMinute()->startOfSecond();
            $from = is_array($state) ? CarbonImmutable::createFromTimestampMs($state['next_from'], 'UTC') : $this->beginning();
            $rescan = is_array($state) ? ($state['rescan_at'] ?? 0) : 0;
            if ($rescan > 0 && $rescan <= now()->timestamp) {
                $from = $this->beginning();
                $rescan = 0;
            }
            $to = $link->platform === 'mt4' ? $cutoff : $from->addDays(31)->min($cutoff);
            if ($from->gte($to)) {
                return "WAIT|cooldown\n";
            }
            $state = ['plan_id' => (string) Str::uuid(), 'page_id' => (string) Str::uuid(), 'zone' => $zone->getName(),
                'from' => $from->getTimestampMs(), 'to' => $to->getTimestampMs(), 'index' => 0, 'total' => null, 'history_digest' => null,
                'broker_from' => $this->brokerMillis($from, $zone), 'broker_to' => $this->brokerMillis($to, $zone),
                'complete' => $link->platform === 'mt5', 'reason' => $link->platform === 'mt4' ? 'loaded_history_only' : 'ok',
                'awaiting' => true, 'rescan_at' => $rescan, 'next_poll' => 0];
            $this->ledger->coverage($link->account, $link->platform, $from->toIso8601String(), $to->toIso8601String(), false, 'importing');
            $this->remember($key, $state);

            return $this->line($state);
        });
    }

    public function page(TerminalLink $authenticated, array $data): string
    {
        return $this->authenticated($authenticated, $data, function (TerminalLink $link, string $key) use ($data): string {
            $state = Cache::get($key);
            abort_unless(is_array($state), 409, 'Piano storico scaduto: richiedere un nuovo piano.');
            $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            if (($state['last_page'] ?? null) === $data['page_id']) {
                abort_unless(hash_equals($state['last_hash'], $hash), 409, 'Replay storico con contenuto differente.');

                return 'ACK|'.$data['page_id']."\n";
            }
            $zone = $this->timezone($link);
            abort_unless($zone !== null && $state['zone'] === $zone->getName(), 409, 'Configurazione fuso storico modificata.');
            abort_unless($state['awaiting'] && $state['plan_id'] === $data['plan_id'] && $state['page_id'] === $data['page_id'] && $state['index'] === $data['index'], 409, 'Pagina fuori sequenza.');
            $from = CarbonImmutable::createFromTimestampMs($state['from'], 'UTC');
            $to = CarbonImmutable::createFromTimestampMs($state['to'], 'UTC');
            if ($data['reason'] === 'window_too_large' && $link->platform === 'mt5') {
                abort_unless($data['deals'] === [] && $data['next_index'] === $data['index'] && $data['total'] > 10000, 422, 'Riduzione finestra non valida.');
                $this->ledger->coverage($link->account, $link->platform, $from->toIso8601String(), $to->toIso8601String(), false, 'window_too_large');
                $state['to'] = $state['from'] + intdiv($state['to'] - $state['from'], 2000) * 1000;
                abort_unless($state['to'] > $state['from'], 422, 'Storico troppo denso per una finestra sicura.');
                $state['broker_to'] = $this->brokerMillis(CarbonImmutable::createFromTimestampMs($state['to'], 'UTC'), $zone);
                $state['index'] = 0;
                $state['total'] = null;
                $state['history_digest'] = null;
                $state['complete'] = true;
                $state['reason'] = 'ok';
                $state['page_id'] = (string) Str::uuid();
                $this->acknowledge($state, $data['page_id'], $hash);
                $this->remember($key, $state);

                return 'ACK|'.$data['page_id']."\n";
            }
            if ($data['reason'] === 'history_changed' || $state['total'] !== null && $state['total'] !== $data['total']
                || $state['history_digest'] !== null && $state['history_digest'] !== $data['history_digest']) {
                $this->ledger->coverage($link->account, $link->platform, $from->toIso8601String(), $to->toIso8601String(), false, 'history_changed');
                $state['index'] = 0;
                $state['total'] = null;
                $state['history_digest'] = null;
                $state['page_id'] = (string) Str::uuid();
                $state['complete'] = $link->platform === 'mt5';
                $state['reason'] = $link->platform === 'mt4' ? 'loaded_history_only' : 'ok';
                $this->acknowledge($state, $data['page_id'], $hash);
                $this->remember($key, $state);

                return 'ACK|'.$data['page_id']."\n";
            }
            abort_unless($data['next_index'] >= $data['index'] && $data['next_index'] <= $data['total']
                && $data['next_index'] - $data['index'] <= 200 && count($data['deals']) <= $data['next_index'] - $data['index'], 422, 'Limiti pagina storica non validi.');
            $deals = [];
            foreach ($data['deals'] as $index => $deal) {
                abort_unless($deal['currency'] === $link->account->currency, 422, 'Valuta contabile differente.');
                abort_unless($deal['broker_time_ms'] >= min($state['broker_from'], $state['broker_to'])
                    && $deal['broker_time_ms'] <= max($state['broker_from'], $state['broker_to']), 422, 'Istante broker fuori dalla finestra assegnata.');
                $occurred = $this->utcMillis($deal['broker_time_ms'], $zone);
                if ($occurred === null) {
                    $this->ledger->coverage($link->account, $link->platform, $from->toIso8601String(), $to->toIso8601String(), false, 'timezone_ambiguous');
                    $state['awaiting'] = false;
                    $state['complete'] = false;
                    $state['next_from'] = $state['to'];
                    $state['next_poll'] = now()->addMinute()->timestamp;
                    $this->remember($key, $state);

                    return "REJECT|timezone_ambiguous\n";
                }
                abort_unless($occurred >= $state['from'] && $occurred <= $state['to'], 422, 'Operazione fuori dalla finestra assegnata.');
                unset($deal['broker_time_ms']);
                $deal['occurred_at'] = CarbonImmutable::createFromTimestampMs($occurred, 'UTC')->format('Y-m-d\TH:i:s.v\Z');
                $deals[] = $deal;
            }
            $result = $deals === [] ? [] : $this->ledger->ingest($link->account, $link->platform, $deals);
            $state['complete'] = $state['complete'] && $data['complete'] && $data['reason'] === 'ok' && ($result['conflicts'] ?? 0) === 0;
            if (! $data['complete'] || $data['reason'] !== 'ok') {
                $state['reason'] = $data['reason'] === 'ok' ? 'source_incomplete' : $data['reason'];
            }
            if (($result['conflicts'] ?? 0) > 0) {
                $state['reason'] = 'history_conflict';
            }
            $state['total'] = $data['total'];
            $state['history_digest'] = $data['history_digest'];
            $state['index'] = $data['next_index'];
            $this->acknowledge($state, $data['page_id'], $hash);
            if ($data['reason'] === 'history_unavailable' || $data['next_index'] === $data['index'] && $data['index'] < $data['total']) {
                $state['complete'] = false;
                $state['reason'] = $data['reason'] === 'ok' ? 'source_incomplete' : $data['reason'];
                $state['next_poll'] = now()->addMinute()->timestamp;
                $state['awaiting'] = false;
                $state['next_from'] = $state['from'];
            } elseif ($state['index'] >= $state['total']) {
                $state['awaiting'] = false;
                $tail = $to->gte(CarbonImmutable::now('UTC')->subSeconds(61));
                $state['next_from'] = $link->platform === 'mt4' ? $this->beginning()->getTimestampMs() : ($tail ? CarbonImmutable::now('UTC')->subDay()->startOfSecond()->getTimestampMs() : $state['to']);
                $state['next_poll'] = $tail || $link->platform === 'mt4' ? now()->addMinute()->timestamp : 0;
                if ($tail && $state['rescan_at'] === 0) {
                    $state['rescan_at'] = now()->addDay()->timestamp;
                }
            } else {
                $state['page_id'] = (string) Str::uuid();
            }
            $this->ledger->coverage($link->account, $link->platform, $from->toIso8601String(), $to->toIso8601String(), ! $state['awaiting'] && $state['complete'], $state['reason']);
            $this->remember($key, $state);

            return 'ACK|'.$data['page_id']."\n";
        });
    }

    private function authenticated(TerminalLink $authenticated, array $data, callable $action): string
    {
        $key = 'terminal-financial:'.$authenticated->id.':'.$authenticated->token_hash;
        $lock = Cache::lock($key.':lock', 120);
        $result = $lock->get(function () use ($authenticated, $data, $action, $key): string {
            return DB::transaction(function () use ($authenticated, $data, $action, $key): string {
                User::whereKey($authenticated->user_id)->lockForUpdate()->firstOrFail();
                $link = TerminalLink::whereKey($authenticated->id)->lockForUpdate()->firstOrFail();
                abort_unless($link->status !== 'revoked' && hash_equals($link->token_hash, $authenticated->token_hash), 401, 'Credenziale terminale revocata.');
                foreach (['platform', 'login', 'server'] as $field) {
                    abort_unless((string) $link->$field === $data['account'][$field], 403, 'Identità terminale differente.');
                }
                $account = $link->account;
                $environment = $data['account']['demo'] ? 'demo' : 'live';
                abort_unless($account !== null && $account->user_id === $link->user_id
                    && in_array($account->mode, ['terminal_demo', 'terminal_live'], true) && app(TradingEnvironment::class)->accountAllowed($account, $environment)
                    && $account->platform === $link->platform && $account->currency === $data['account']['currency'], 403, 'Conto demo non verificato o valuta differente.');
                abort_unless(abs(now()->getTimestampMs() - $data['observed_at']) <= 60000, 422, 'Clock reporter non aggiornato.');

                return $action($link, $key);
            }, 3);
        });
        abort_unless(is_string($result), 409, 'Un altro reporter sta elaborando questo collegamento.');

        return $result;
    }

    private function remember(string $key, array $state): void
    {
        DB::afterCommit(fn () => Cache::put($key, $state, now()->addDays(7)));
    }

    private function acknowledge(array &$state, string $page, string $hash): void
    {
        $state['last_page'] = $page;
        $state['last_hash'] = $hash;
    }

    private function beginning(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->subDays(max(1, min(3650, (int) config('financial.history_days', 366))))->startOfDay();
    }

    private function timezone(TerminalLink $link): ?DateTimeZone
    {
        $zones = config('financial.terminal_timezones', []);
        $zone = is_array($zones) ? ($zones[$link->id] ?? null) : null;

        return is_string($zone) && in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) ? new DateTimeZone($zone) : null;
    }

    private function brokerMillis(CarbonImmutable $utc, DateTimeZone $zone): int
    {
        return CarbonImmutable::parse($utc->setTimezone($zone)->format('Y-m-d H:i:s.v'), 'UTC')->getTimestampMs();
    }

    private function utcMillis(int $brokerMillis, DateTimeZone $zone): ?int
    {
        $seconds = intdiv($brokerMillis, 1000);
        $transitions = $zone->getTransitions($seconds - 172800, $seconds + 172800);
        $offsets = array_unique(array_column($transitions ?: [], 'offset'));
        $matches = [];
        foreach ($offsets as $offset) {
            $candidate = $brokerMillis - $offset * 1000;
            if ($this->brokerMillis(CarbonImmutable::createFromTimestampMs($candidate, 'UTC'), $zone) === $brokerMillis) {
                $matches[] = $candidate;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    private function line(array $state): string
    {
        return implode('|', ['HISTORY', $state['plan_id'], $state['page_id'], $state['broker_from'], $state['broker_to'], $state['index'], 200])."\n";
    }
}
