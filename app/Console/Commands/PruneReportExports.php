<?php

namespace App\Console\Commands;

use App\Services\ReportExports;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('report-exports:prune {--limit=100 : Maximum requests to inspect, from 1 to 1000}')]
#[Description('Expire private CSV exports and retry bounded cleanup without removing their ledger')]
class PruneReportExports extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(ReportExports $exports): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($limit === false) {
            $this->error('Il limite deve essere un intero da 1 a 1000.');

            return self::FAILURE;
        }
        $result = $exports->prune($limit);
        $this->line('Richieste controllate: '.$result['processed'].'. Percorsi rimossi o già assenti: '.$result['deleted'].'. Errori di pulizia: '.$result['errors'].'.');

        return $result['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
