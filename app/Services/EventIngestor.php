<?php

namespace App\Services;

use App\Jobs\ProcessCopyExecution;
use App\Models\AuditEntry;
use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\TradeEvent;
use App\Models\TradingAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EventIngestor
{
    public function ingest(int $userId, array $data): array
    {
        // Canonical types/order: different JSON field ordering is the same payload.
        $canonical = [];
        foreach (['event_id', 'master_account_id', 'position_ref', 'kind', 'symbol', 'side', 'volume_micros'] as $key) {
            $canonical[$key] = in_array($key, ['master_account_id', 'volume_micros']) ? (int) $data[$key] : (string) $data[$key];
        }
        $hash = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($userId, $canonical, $hash) {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $master = TradingAccount::where('user_id', $userId)->findOrFail($canonical['master_account_id']);
            $existing = TradeEvent::where('user_id', $userId)->where('event_id', $canonical['event_id'])->first();
            if ($existing) {
                abort_unless(hash_equals($existing->payload_hash, $hash), 409, 'event_id già utilizzato con un payload differente.');

                return [$existing, false];
            }
            if ($master->mode !== 'paper') {
                abort(422, 'Solo simulazione disponibile.');
            }
            if (CopyRule::where('follower_account_id', $master->id)->exists()) {
                $this->invalid('Un follower non può pubblicare eventi master.');
            }
            $history = TradeEvent::where('master_account_id', $master->id)->where('position_ref', $canonical['position_ref']);
            if ((clone $history)->where('kind', $canonical['kind'])->exists()) {
                $this->invalid('Evento già presente per questa posizione. Riutilizzare event_id per il replay.');
            }
            if ($canonical['kind'] === 'close') {
                $open = (clone $history)->where('kind', 'open')->first();
                if (! $open) {
                    $this->invalid('Apertura master non trovata.');
                }
                foreach (['symbol', 'side', 'volume_micros'] as $field) {
                    if ((string) $open->$field !== (string) $canonical[$field]) {
                        $this->invalid('La chiusura completa deve corrispondere all’apertura.');
                    }
                }
            }
            $event = TradeEvent::create([...$canonical, 'user_id' => $userId, 'payload_hash' => $hash]);
            // Close only to the same set of rules snapshotted for the opening.
            $rules = CopyRule::where('user_id', $userId)->where('master_account_id', $master->id);
            if ($canonical['kind'] === 'open') {
                $rules->where('enabled', true);
            } else {
                $rules->whereIn('id', CopyExecution::where('trade_event_id', $open->id)->select('copy_rule_id'));
            }
            foreach ($rules->get() as $rule) {
                $execution = CopyExecution::create(['user_id' => $userId, 'trade_event_id' => $event->id, 'copy_rule_id' => $rule->id]);
                // Explicit database queue on SAME connection: queue row commits with event.
                ProcessCopyExecution::dispatch($execution->id)->onConnection('database')->onQueue('copy');
            }
            AuditEntry::create(['user_id' => $userId, 'action' => 'event.accepted', 'context' => ['event_id' => $event->event_id]]);

            return [$event, true];
        }, 3);
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['event' => $message]);
    }
}
