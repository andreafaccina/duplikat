<?php

namespace App\Trading\CTrader;

use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use Throwable;

class WorkerProcessFactory
{
    public function start(int $connectionId): InvokedProcess
    {
        if ($connectionId < 1) {
            throw new InvalidArgumentException('A positive connection identifier is required.');
        }

        return Process::path(base_path())->forever()->quietly()->start([PHP_BINARY, base_path('artisan'), 'ctrader:work', (string) $connectionId, '--no-interaction', '--no-ansi']);
    }

    public function requestStop(InvokedProcess $process): void
    {
        try {
            $process->signal(15);
        } catch (Throwable) {
            $process->stop(0);
        }
    }

    public function forceStop(InvokedProcess $process): void
    {
        $process->stop(0, 9);
    }
}
