<?php

namespace App\Services;

use App\Jobs\ProcessCopyExecution;
use App\Models\AuditEntry;
use App\Models\BillingUsage;
use App\Models\CopyExecution;
use App\Models\PaperPosition;
use App\Models\TradeEvent;
use App\Models\TradingAccount;
use App\Models\User;
use App\Trading\Terminal\TerminalSymbolMapping;
use Illuminate\Support\Facades\DB;

class PaperExecutionRecovery
{
    /** @return array{execution: CopyExecution, replayed: bool} */
    public function retry(int $userId, int $executionId, int $generation): array
    {
        return DB::transaction(function () use ($userId, $executionId, $generation): array {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $execution = CopyExecution::where('user_id', $userId)->with(['event', 'rule'])->findOrFail($executionId);
            $this->validateContext($execution, $userId);
            if ($execution->dispatch_generation === $generation + 1 && in_array($execution->status, ['pending', 'simulated', 'rejected'], true)) {
                return ['execution' => $execution, 'replayed' => true];
            }
            abort_unless($execution->dispatch_generation === $generation, 409, 'Il tentativo è cambiato. Aggiorna il registro prima di rivalutare.');
            abort_unless($execution->status === 'failed' && $execution->reason === 'queue_attempts_exhausted', 409, 'Solo un’elaborazione paper fallita dopo i tentativi di coda può essere rivalutata.');
            if ($execution->event->kind === 'open') {
                $this->validateOpening($execution, $userId);
            } else {
                $this->validateClosing($execution, $userId);
            }
            $execution->update(['dispatch_generation' => $generation + 1, 'status' => 'pending', 'reason' => null, 'volume_micros' => null, 'processed_at' => null]);
            ProcessCopyExecution::dispatch($execution->id, $execution->dispatch_generation)->onConnection('database')->onQueue('copy')->beforeCommit();
            AuditEntry::create(['user_id' => $userId, 'action' => 'execution.recovery_requested', 'context' => [
                'execution_id' => $execution->id, 'previous_generation' => $generation, 'dispatch_generation' => $execution->dispatch_generation,
            ]]);

            return ['execution' => $execution, 'replayed' => false];
        }, 3);
    }

    private function validateContext(CopyExecution $execution, int $userId): void
    {
        $event = $execution->event;
        $rule = $execution->rule;
        abort_unless($event !== null && $rule !== null && $event->user_id === $userId && $rule->user_id === $userId
            && $event->master_account_id === $rule->master_account_id, 404);
        $accounts = TradingAccount::where('user_id', $userId)->whereIn('id', [$rule->master_account_id, $rule->follower_account_id])->get()->keyBy('id');
        abort_unless($accounts->count() === 2, 404);
        abort_unless($accounts->every(fn (TradingAccount $account): bool => $account->mode === 'paper')
            && in_array($event->kind, ['open', 'close'], true) && app(TerminalSymbolMapping::class)->validIdentifier($event->symbol)
            && in_array($event->side, ['buy', 'sell'], true) && (int) $event->volume_micros > 0
            && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $event->position_ref) === 1, 409, 'L’esecuzione non appartiene a un contesto paper recuperabile.');
    }

    private function validateOpening(CopyExecution $execution, int $userId): void
    {
        $event = $execution->event;
        abort_if(TradeEvent::where('master_account_id', $event->master_account_id)->where('position_ref', $event->position_ref)->where('kind', 'close')->exists(),
            409, 'La posizione master ha già una chiusura registrata. Non può essere riaperta dal recupero.');
        abort_if(PaperPosition::where('copy_rule_id', $execution->copy_rule_id)->where('position_ref', $event->position_ref)->exists(),
            409, 'Esiste già una posizione paper associata. Verifica il registro prima di intervenire.');
        abort_if(BillingUsage::where('user_id', $userId)->where('reference', 'paper:execution:'.$execution->id)->exists(),
            409, 'Esiste già un utilizzo quota associato. Verifica il registro prima di intervenire.');
    }

    private function validateClosing(CopyExecution $execution, int $userId): void
    {
        $event = $execution->event;
        $open = TradeEvent::where('user_id', $userId)->where('master_account_id', $event->master_account_id)
            ->where('position_ref', $event->position_ref)->where('kind', 'open')->first();
        abort_unless($open !== null && $open->symbol === $event->symbol && $open->side === $event->side
            && (string) $open->volume_micros === (string) $event->volume_micros
            && CopyExecution::where('user_id', $userId)->where('trade_event_id', $open->id)->where('copy_rule_id', $execution->copy_rule_id)->where('status', 'simulated')->exists(),
            409, 'L’apertura paper originale non è confermata nel registro.');
        abort_unless(PaperPosition::where('user_id', $userId)->where('copy_rule_id', $execution->copy_rule_id)
            ->where('follower_account_id', $execution->rule->follower_account_id)->where('position_ref', $event->position_ref)
            ->where('symbol', $event->symbol)->where('side', $event->side)->where('status', 'open')->where('volume_micros', '>', 0)->exists(),
            409, 'La posizione paper originale non è più aperta o richiede verifica.');
    }
}
