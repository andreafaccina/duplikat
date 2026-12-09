<?php

namespace App\Console\Commands;

use App\Services\CTraderOAuth;
use App\Services\RuntimeHeartbeat;
use App\Services\RuntimeIdentity;
use App\Trading\CTrader\CTraderSupervisor;
use App\Trading\CTrader\SupervisorOptions;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Throwable;

class CTraderSupervise extends Command
{
    protected $signature = 'ctrader:supervise {--concurrency= : Numero massimo di processi figli locali} {--shard-count= : Numero totale di partizioni} {--shard-index= : Indice della partizione da zero} {--max-runtime=0 : Secondi prima di avviare lo spegnimento, zero per restare attivo}';

    protected $description = 'Supervisiona i worker cTrader autorizzati con concorrenza limitata e lease per collegamento';

    public function handle(CTraderSupervisor $supervisor, CTraderOAuth $oauth, RuntimeHeartbeat $heartbeats): int
    {
        try {
            $options = SupervisorOptions::configured($this->integerOption('concurrency'), $this->integerOption('shard-count'), $this->integerOption('shard-index'));
            $maximum = $this->option('max-runtime');
            if (! is_string($maximum) || preg_match('/^[0-9]{1,6}(\.[0-9]{1,3})?$/D', $maximum) !== 1 || (float) $maximum > 86400) {
                throw new InvalidArgumentException('Invalid maximum runtime.');
            }
            $maxRuntime = (float) $maximum;
            $instance = RuntimeIdentity::name('ctrader_supervisor');
        } catch (InvalidArgumentException) {
            $this->error('Configurazione supervisor non valida: verifica limiti, partizioni e durata.');

            return self::INVALID;
        }
        if (! $oauth->configured()) {
            $this->error('Configurare le credenziali cTrader sul server prima di avviare il supervisor.');

            return self::FAILURE;
        }
        $running = true;
        if (extension_loaded('pcntl')) {
            $this->trap([15, 2], function () use (&$running): void {
                $running = false;
            });
        }
        $started = $this->monotonicTime();
        $nextHeartbeat = 0.0;
        $stopping = false;
        $result = self::SUCCESS;
        $ttl = max(45, (int) ceil($options->pollSeconds * 3) + 5);
        try {
            $heartbeats->record('ctrader_supervisor', $instance, 'running', $ttl, $supervisor->statistics($options));
            while (true) {
                $time = $this->monotonicTime();
                if (! $running || ($maxRuntime > 0 && $time - $started >= $maxRuntime)) {
                    if (! $stopping) {
                        $supervisor->requestShutdown($options->stopGraceSeconds, $time);
                        $stopping = true;
                        $heartbeats->record('ctrader_supervisor', $instance, 'stopping', $ttl, $supervisor->statistics($options, $time));
                    }
                    if ($supervisor->drain($time)) {
                        break;
                    }
                } else {
                    $supervisor->tick($options, $time);
                }
                if ($time >= $nextHeartbeat) {
                    $heartbeats->record('ctrader_supervisor', $instance, $stopping ? 'stopping' : 'running', $ttl, $supervisor->statistics($options, $time));
                    $nextHeartbeat = $time + 10;
                }
                Sleep::for($stopping ? 100 : (int) ceil($options->pollSeconds * 1000))->milliseconds();
            }
        } catch (Throwable) {
            $result = self::FAILURE;
            $this->error('Supervisor interrotto: verificare il backend e i limiti dei processi.');
        } finally {
            try {
                if (! $stopping) {
                    $supervisor->requestShutdown($options->stopGraceSeconds, $this->monotonicTime());
                    $deadline = $this->monotonicTime() + $options->stopGraceSeconds;
                    while (! $supervisor->drain($this->monotonicTime()) && $this->monotonicTime() < $deadline) {
                        Sleep::for(100)->milliseconds();
                    }
                }
                $supervisor->forceShutdown();
            } catch (Throwable) {
                $result = self::FAILURE;
                $this->error('Arresto dei processi incompleto: controllare il runtime del supervisor.');
            }
            try {
                $heartbeats->record('ctrader_supervisor', $instance, $result === self::SUCCESS ? 'stopped' : 'error', 1, $supervisor->statistics($options));
            } catch (Throwable) {
                $result = self::FAILURE;
            }
        }

        return $result;
    }

    private function integerOption(string $name): ?int
    {
        $value = $this->option($name);
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || preg_match('/^(0|[1-9][0-9]{0,5})$/D', $value) !== 1) {
            throw new InvalidArgumentException('Invalid supervisor integer option.');
        }

        return (int) $value;
    }

    protected function monotonicTime(): float
    {
        return hrtime(true) / 1_000_000_000;
    }
}
