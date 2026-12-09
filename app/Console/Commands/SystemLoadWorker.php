<?php

namespace App\Console\Commands;

use App\Services\LoadTesting\LoadTestGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Throwable;

class SystemLoadWorker extends Command
{
    protected $signature = 'system:load-worker {run : Identificatore del test isolato} {--timeout=60}';

    protected $description = 'Esegue soltanto job paper del test isolato dopo aver verificato database e identificatore della fixture';

    public function handle(LoadTestGuard $guard): int
    {
        $timeout = $this->option('timeout');
        if (! is_string($timeout) || preg_match('/^[1-9][0-9]?$/D', $timeout) !== 1 || (int) $timeout > 60) {
            return self::INVALID;
        }
        try {
            $guard->assertWorker((string) $this->argument('run'));
            $guard->disableOutbound();

            return Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'copy', '--stop-when-empty' => true,
                '--sleep' => 0, '--tries' => 1, '--timeout' => min(20, (int) $timeout), '--max-time' => (int) $timeout, '--no-interaction' => true]);
        } catch (Throwable) {
            $this->error('Worker load isolato rifiutato o interrotto.');

            return self::FAILURE;
        }
    }
}
