<?php

namespace App\Console\Commands;

use App\Services\RuntimeHeartbeat;
use App\Services\RuntimeIdentity;
use App\Services\SystemChecks;
use Illuminate\Console\Command;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use Throwable;

class RuntimeQueueWork extends Command
{
    protected $signature = 'runtime:queue-work {queue}
        {--timeout=} {--tries=} {--sleep=1} {--max-time=3600} {--max-jobs=0}
        {--once} {--stop-when-empty}';

    protected $description = 'Esegue una coda autorizzata con heartbeat locale e timeout coerenti';

    public function handle(RuntimeHeartbeat $heartbeats, SystemChecks $checks): int
    {
        $queue = (string) $this->argument('queue');
        try {
            if (! in_array($queue, ['copy', 'notifications', 'exports'], true)
                || ! $checks->queueCompatible()) {
                throw new InvalidArgumentException;
            }
            $timeout = $this->boundedOption('timeout', $queue === 'exports' ? 60 : 20, 1, 60);
            $tries = $this->boundedOption('tries', ['copy' => 30, 'notifications' => 5, 'exports' => 1][$queue], 1, 30);
            $sleep = $this->boundedOption('sleep', 1, 0, 5);
            $maxTime = $this->boundedOption('max-time', 3600, 1, 86400);
            $maxJobs = $this->boundedOption('max-jobs', 0, 0, 1000000);
            if ((int) config('queue.connections.database.retry_after') <= $timeout + 5) {
                throw new InvalidArgumentException;
            }
            $instance = RuntimeIdentity::name($queue);
        } catch (InvalidArgumentException) {
            $this->error('Configurazione worker non valida: controllare coda, limiti e retry_after.');

            return self::INVALID;
        }
        $active = true;
        $processed = $failed = 0;
        $lastPulse = 0.0;
        $pulse = function (bool $required = false) use ($heartbeats, $queue, $instance, &$processed, &$failed, &$lastPulse): void {
            $time = hrtime(true) / 1_000_000_000;
            if (! $required && $time - $lastPulse < 10) {
                return;
            }
            $lastPulse = $time;
            try {
                $heartbeats->record('queue_worker', $instance, 'running', 180, ['queue' => $queue, 'processed' => $processed, 'failed' => $failed]);
            } catch (Throwable $exception) {
                if ($required) {
                    throw $exception;
                }
                // Telemetry failure must never retry an already executed trading operation.
            }
        };
        try {
            $pulse(true);
        } catch (Throwable) {
            $this->error('Backend heartbeat non disponibile: worker non avviato.');

            return self::FAILURE;
        }
        Event::listen(Looping::class, function (Looping $event) use (&$active, $queue, $pulse): void {
            if ($active && $event->connectionName === 'database' && $event->queue === $queue) {
                $pulse();
            }
        });
        Event::listen(JobProcessed::class, function (JobProcessed $event) use (&$active, &$processed, $queue, $pulse): void {
            if ($active && $event->connectionName === 'database' && $event->job->getQueue() === $queue) {
                $processed++;
                $pulse();
            }
        });
        Event::listen(JobFailed::class, function (JobFailed $event) use (&$active, &$failed, $queue, $pulse): void {
            if ($active && $event->connectionName === 'database' && $event->job->getQueue() === $queue) {
                $failed++;
                $pulse();
            }
        });
        $result = self::FAILURE;
        try {
            $result = $this->callSilent('queue:work', ['connection' => 'database', '--queue' => $queue,
                '--timeout' => $timeout, '--tries' => $tries, '--sleep' => $sleep, '--max-time' => $maxTime,
                '--max-jobs' => $maxJobs, '--once' => (bool) $this->option('once'), '--stop-when-empty' => (bool) $this->option('stop-when-empty')]);
        } catch (Throwable) {
            $this->error('Worker interrotto: verificare backend e configurazione.');
        } finally {
            $active = false;
            try {
                $heartbeats->record('queue_worker', $instance, $result === self::SUCCESS ? 'stopped' : 'error', 1,
                    ['queue' => $queue, 'processed' => $processed, 'failed' => $failed]);
            } catch (Throwable) {
                // The expired running heartbeat will make this instance unhealthy.
            }
        }

        return $result;
    }

    private function boundedOption(string $name, int $default, int $minimum, int $maximum): int
    {
        $value = $this->option($name);
        if ($value === null) {
            return $default;
        }
        if (! is_string($value) || preg_match('/^(0|[1-9][0-9]{0,6})$/D', $value) !== 1 || (int) $value < $minimum || (int) $value > $maximum) {
            throw new InvalidArgumentException;
        }

        return (int) $value;
    }
}
