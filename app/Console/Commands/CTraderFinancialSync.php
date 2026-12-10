<?php

namespace App\Console\Commands;

use App\Models\TradingAccount;
use App\Services\FinancialLedger;
use App\Trading\CTrader\FinancialHistorySynchronizer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('ctrader:financial-sync {account : ID del conto cTrader demo} {--from= : Inizio inclusivo UTC ISO 8601} {--to= : Fine inclusiva UTC ISO 8601} {--max-requests=20 : Budget richieste storiche (1-20)}')]
#[Description('Importa uno storico economico cTrader demo limitato, senza ordini e fuori dal percorso di copia')]
class CTraderFinancialSync extends Command
{
    public function handle(FinancialHistorySynchronizer $history): int
    {
        $id = (string) $this->argument('account');
        $budget = (string) $this->option('max-requests');
        if (preg_match('/^[1-9][0-9]{0,17}$/D', $id) !== 1 || preg_match('/^(?:[1-9]|1[0-9]|20)$/D', $budget) !== 1) {
            $this->error('financial_history_bounds_invalid');

            return self::FAILURE;
        }
        $account = TradingAccount::find((int) $id);
        if (! $account) {
            $this->error('financial_history_account_unavailable');

            return self::FAILURE;
        }
        try {
            $to = $this->option('to') === null ? now()->getTimestampMs() : FinancialLedger::timestamp($this->option('to'));
            $from = $this->option('from') === null ? $to - 86400000 : FinancialLedger::timestamp($this->option('from'));
            $result = $history->sync($account, $from, $to, (int) $budget);
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));

            return $result['complete'] ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $exception) {
            $safe = ['financial_history_bounds_invalid', 'financial_history_not_configured', 'financial_history_connection_unavailable', 'financial_history_busy',
                'financial_history_account_mismatch', 'financial_history_currency_unavailable', 'financial_history_ownership_changed', 'ctrader_worker_lease_lost'];
            $this->error(in_array($exception->getMessage(), $safe, true) ? $exception->getMessage() : 'financial_history_sync_failed');

            return self::FAILURE;
        }
    }
}
