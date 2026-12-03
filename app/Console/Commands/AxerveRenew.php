<?php

namespace App\Console\Commands;

use App\Services\Billing\AxervePayments;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('billing:renew-axerve {--limit=100 : Maximum due mandates per run}')]
#[Description('Reconcile uncertain Axerve payments and submit each due monthly renewal at most once')]
class AxerveRenew extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(AxervePayments $payments): int
    {
        $count = $payments->renewDue((int) $this->option('limit'));
        $this->info('Rinnovi Axerve avviati: '.$count.'. Gli esiti incerti rimangono in riconciliazione.');

        return self::SUCCESS;
    }
}
