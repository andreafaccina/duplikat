<?php

namespace App\Console\Commands;

use App\Models\CTraderConnection;
use App\Services\CTraderOAuth;
use App\Trading\CTrader\ConnectionLease;
use App\Trading\CTrader\DemoClientFactory;
use App\Trading\CTrader\DemoCopier;
use App\Trading\CTrader\ProtocolException;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

class CTraderWork extends Command
{
    protected $signature = 'ctrader:work {connection : ID del collegamento OAuth demo} {--once : Una sola riconciliazione} {--sleep=2 : Secondi tra le riconciliazioni}';

    protected $description = 'Mantiene il collegamento cTrader demo e copia le posizioni con riconciliazione persistente';

    public function handle(CTraderOAuth $oauth, DemoClientFactory $factory, DemoCopier $copier, ConnectionLease $leases): int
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
        try {
            while ($running) {
                try {
                    $leases->renew($connectionId, $owner);
                    $connection->refresh();
                    $token = $oauth->accessToken($connection);
                    if (! $client) {
                        $client = $factory->make();
                        $client->connect();
                    }
                    $copier->cycle($connection, $client, $token, $owner);
                    $failures = 0;
                    if ($this->option('once')) {
                        $this->info('Riconciliazione demo completata.');

                        return self::SUCCESS;
                    }
                    for ($second = 0; $second < max(1, min(5, (int) $this->option('sleep'))); $second++) {
                        $client->drain();
                        Sleep::for(1)->seconds();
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
}
