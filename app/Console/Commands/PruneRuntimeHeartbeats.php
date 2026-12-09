<?php

namespace App\Console\Commands;

use App\Services\RuntimeHeartbeat;
use Illuminate\Console\Command;
use Throwable;

class PruneRuntimeHeartbeats extends Command
{
    protected $signature = 'runtime:prune {--retention=86400} {--limit=500}';

    protected $description = 'Elimina in lotti soltanto gli heartbeat scaduti oltre la conservazione';

    public function handle(RuntimeHeartbeat $heartbeats): int
    {
        $retention = $this->option('retention');
        $limit = $this->option('limit');
        if (! is_string($retention) || preg_match('/^(0|[1-9][0-9]{0,7})$/D', $retention) !== 1 || (int) $retention > 31536000
            || ! is_string($limit) || preg_match('/^[1-9][0-9]{0,3}$/D', $limit) !== 1 || (int) $limit > 5000) {
            return self::INVALID;
        }
        try {
            $this->info('Heartbeat eliminati: '.$heartbeats->forgetExpired((int) $retention, (int) $limit));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Pulizia heartbeat non disponibile.');

            return self::FAILURE;
        }
    }
}
