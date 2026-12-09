<?php

namespace App\Console\Commands;

use App\Services\OperationsSnapshot;
use Illuminate\Console\Command;
use Throwable;

class RuntimeReady extends Command
{
    protected $signature = 'runtime:ready';

    protected $description = 'Verifica dipendenze, schema e configurazione del runtime';

    public function handle(OperationsSnapshot $snapshot): int
    {
        try {
            $result = $snapshot->ready();
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));

            return $result['status'] === 'ready' ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $this->error('Controllo runtime non disponibile.');

            return self::FAILURE;
        }
    }
}
