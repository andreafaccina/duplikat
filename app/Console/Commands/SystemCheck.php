<?php

namespace App\Console\Commands;

use App\Services\SystemChecks;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[Signature('system:check {--json : Print a machine-readable snapshot without styling}')]
#[Description('Read local configuration, database schema and queue backlog without changing application state')]
class SystemCheck extends Command
{
    public function handle(SystemChecks $checks): int
    {
        $snapshot = $checks->snapshot();
        if ($this->option('json')) {
            $this->output->writeln(json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line('Controlli locali: '.$snapshot['status'].' · '.$snapshot['checked_at']);
            $this->table(['Controllo', 'Stato', 'Esito'], array_map(
                static fn (array $check): array => [$check['code'], $check['status'], $check['message']], $snapshot['checks'],
            ));
            $queues = [];
            foreach ($snapshot['checks'] as $check) {
                if (! isset($check['counts'], $check['queue'])) {
                    continue;
                }
                $row = [$check['queue']];
                foreach (['ready', 'delayed', 'reserved', 'expired'] as $category) {
                    $count = $check['counts'][$category];
                    $row[] = ($count['capped'] ? '>=' : '').$count['count'];
                }
                $row[] = $check['oldest_ready_age_seconds'] === null ? '—' : $check['oldest_ready_age_seconds'].' s';
                $queues[] = $row;
            }
            if ($queues !== []) {
                $this->table(['Coda', 'Disponibili', 'Differiti', 'Riservati', 'Prenotazioni scadute', 'Attesa disponibile'], $queues);
            }
            $this->line('Questo controllo non certifica worker, cache remota, broker, pagamenti, email o capacità di carico.');
        }

        return $snapshot['status'] === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
