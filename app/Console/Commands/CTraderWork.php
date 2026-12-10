<?php

namespace App\Console\Commands;

use App\Models\CTraderConnection;
use App\Services\CTraderOAuth;
use App\Trading\CTrader\AsyncDemoClientContract;
use App\Trading\CTrader\ConnectionLease;
use App\Trading\CTrader\DemoClient;
use App\Trading\CTrader\DemoClientFactory;
use App\Trading\CTrader\DemoCopier;
use App\Trading\CTrader\ProtocolException;
use App\Trading\CTrader\WorkerFinancialHistory;
use App\Trading\TradingEnvironment;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

class CTraderWork extends Command
{
    protected $signature = 'ctrader:work {connection : ID del collegamento OAuth demo} {--once : Una sola riconciliazione} {--reconcile-interval= : Secondi tra le riconciliazioni periodiche} {--sleep= : Alias di reconcile-interval per compatibilità}';

    protected $description = 'Mantiene il collegamento cTrader demo e copia le posizioni con riconciliazione persistente';

    public function handle(CTraderOAuth $oauth, DemoClientFactory $factory, DemoCopier $copier, ConnectionLease $leases, WorkerFinancialHistory $financial): int
    {
        if (! $oauth->configured()) {
            $this->error('Configurare CTRADER_CLIENT_ID, CTRADER_CLIENT_SECRET e CTRADER_REDIRECT_URI sul server.');

            return self::FAILURE;
        }
        $connectionId = (int) $this->argument('connection');
        $connection = CTraderConnection::find($connectionId);
        $owner = (string) Str::uuid();
        if (! $connection || ! $leases->acquire($connectionId, $owner)) {
            $this->error('Collegamento non disponibile, revocato o già gestito da un worker.');

            return self::FAILURE;
        }
        $running = true;
        if (extension_loaded('pcntl')) {
            $this->trap([SIGTERM, SIGINT], function () use (&$running): void {
                $running = false;
            });
        }
        $client = null;
        $failures = 0;
        $tokenFingerprint = null;
        $needsReconciliation = true;
        $nextReconciliationAt = 0.0;
        $reconciliationInterval = max(1.0, min(30.0, (float) ($this->option('reconcile-interval') ?? $this->option('sleep') ?? config('ctrader.reconcile_interval_seconds', 15))));
        try {
            while ($running) {
                try {
                    $leases->renew($connectionId, $owner);
                    $connection->refresh();
                    if (in_array($connection->maintenance_state, ['requested', 'running'], true) || ! app(TradingEnvironment::class)->enabled($connection->environment ?? 'demo')) {
                        return self::SUCCESS;
                    }
                    $token = $oauth->accessToken($connection);
                    $currentTokenFingerprint = hash('sha256', $token);
                    if ($client && ($tokenFingerprint !== $currentTokenFingerprint || ($client instanceof DemoClient && $client->environment() !== ($connection->environment ?? 'demo')))) {
                        $client->close();
                        $client = null;
                    }
                    if (! $client) {
                        $financial->reset($connectionId);
                        $client = ($connection->environment ?? 'demo') === 'demo' ? $factory->make() : $factory->makeEnvironment('live');
                        $client->connect();
                        $tokenFingerprint = $currentTokenFingerprint;
                        $needsReconciliation = true;
                    }
                    if ($needsReconciliation || $this->monotonicTime() >= $nextReconciliationAt) {
                        $copier->cycle($connection, $client, $token, $owner);
                        $needsReconciliation = false;
                        $nextReconciliationAt = $this->monotonicTime() + $reconciliationInterval;
                        $failures = 0;
                        if ($this->option('once')) {
                            $this->info('Riconciliazione demo completata.');

                            return self::SUCCESS;
                        }
                    }
                    $events = $client->waitForEvents(min(1.0, max(0.0, $nextReconciliationAt - $this->monotonicTime())));
                    foreach ($events as $event) {
                        if (in_array((int) ($event['payloadType'] ?? 0), [2147, 2148, 2164], true)) {
                            throw new ProtocolException('ACCOUNT_SESSION_CHANGED');
                        }
                    }
                    if ($events !== []) {
                        $needsReconciliation = true;
                    } elseif ($client instanceof AsyncDemoClientContract) {
                        try {
                            $financial->tick($connection, $client, $token, $owner);
                        } catch (Throwable) {
                            $financial->reset($connectionId);
                        }
                    }
                } catch (Throwable $e) {
                    $client?->close();
                    $client = null;
                    $code = $e instanceof ProtocolException ? 'broker_connection_error' : 'connector_requires_attention';
                    CTraderConnection::whereKey($connectionId)->where('lease_owner', $owner)->where('status', '!=', 'revoked')
                        ->update(['status' => 'error', 'last_error' => $code]);
                    $this->warn($code.' (collegamento '.$connectionId.'). Nessun ordine incerto verrà reinviato automaticamente.');
                    if ($this->option('once')) {
                        return self::FAILURE;
                    }
                    $current = $connection->fresh();
                    if (! $current || $current->status === 'revoked' || $current->lease_owner !== $owner || ! $current->lease_expires_at?->isFuture()) {
                        return self::FAILURE;
                    }
                    Sleep::for(min(30, 2 ** min(++$failures, 5)))->seconds();
                }
            }
        } finally {
            $client?->close();
            $leases->release($connectionId, $owner);
        }

        return self::SUCCESS;
    }

    protected function monotonicTime(): float
    {
        return hrtime(true) / 1_000_000_000;
    }
}
