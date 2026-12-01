<?php

namespace App\Trading;

use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\TradeEvent;
use App\Models\TradingAccount;
use App\Models\User;

interface ExecutionAdapter
{
    /** Called under an owner lock and transaction. False means wait for earlier open. */
    public function execute(CopyExecution $execution, TradeEvent $event, CopyRule $rule, TradingAccount $follower, User $owner): bool;
}
