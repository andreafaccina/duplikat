<?php

namespace App\Console\Commands;

use App\Services\CTraderOAuth;
use App\Trading\CTrader\ConnectionMaintenance;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ctrader:maintain')]
#[Description('Command description')]
class CTraderMaintain extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(ConnectionMaintenance $maintenance, CTraderOAuth $oauth): int
    {
        $maintenance->runOne($oauth);

        return self::SUCCESS;
    }
}
