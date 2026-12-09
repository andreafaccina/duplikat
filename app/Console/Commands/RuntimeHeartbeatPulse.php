<?php

namespace App\Console\Commands;

use App\Services\RuntimeHeartbeat;
use App\Services\RuntimeIdentity;
use Illuminate\Console\Command;
use Throwable;

class RuntimeHeartbeatPulse extends Command
{
    protected $signature = 'runtime:heartbeat {component : Componente runtime autorizzato} {--instance= : Identificatore del processo, predefinito hostname e componente} {--ttl=45 : Secondi di validita}';

    protected $description = 'Registra un impulso interno del runtime senza dati di trading o credenziali';

    public function handle(RuntimeHeartbeat $heartbeats): int
    {
        $ttl = $this->option('ttl');
        if (! is_string($ttl) || preg_match('/^[1-9][0-9]{0,3}$/D', $ttl) !== 1 || (int) $ttl > 3600) {
            $this->error('Durata heartbeat non valida.');

            return self::INVALID;
        }
        try {
            $heartbeats->record((string) $this->argument('component'), $this->option('instance') ?? RuntimeIdentity::name((string) $this->argument('component')), 'running', (int) $ttl);
        } catch (Throwable) {
            $this->error('Heartbeat non registrato: verificare componente, istanza e backend.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
