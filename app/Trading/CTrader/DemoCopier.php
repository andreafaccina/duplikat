<?php

namespace App\Trading\CTrader;

use App\Models\AuditEntry;
use App\Models\CopyRule;
use App\Models\CTraderCommand;
use App\Models\CTraderConnection;
use App\Models\CTraderCopy;
use App\Models\CTraderSymbol;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Trading\OpeningPolicy;
use App\Trading\PositionLimit;
use App\Trading\SymbolExposureLimit;
use Brick\Math\BigInteger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class DemoCopier
{
    public function __construct(private ConnectionLease $leases, private Entitlements $entitlements, private CTraderSymbolMapping $mapping, private OpeningPolicy $openingPolicy,
        private PositionLimit $positionLimit, private CTraderPositionLimit $positionCount, private SymbolExposureLimit $symbolExposureLimit) {}

    /** Authoritative snapshots, not replayed old execution events, drive the copier. */
    public function cycle(CTraderConnection $connection, DemoClientContract $client, string $token, string $leaseOwner): void
    {
        $accounts = TradingAccount::where('user_id', $connection->user_id)->where('ctrader_connection_id', $connection->id)
            ->where('mode', 'ctrader_demo')->get()->keyBy('id');
        $snapshots = [];
        $pendingPositionIds = [];
        foreach ($accounts as $account) {
            $this->leases->renew($connection->id, $leaseOwner);
            $client->request(2102, ['ctidTraderAccountId' => (int) $account->broker_account_id, 'accessToken' => $token], 2103);
            $result = $client->request(2124, ['ctidTraderAccountId' => (int) $account->broker_account_id], 2125);
            if ((string) ($result['ctidTraderAccountId'] ?? '') !== (string) $account->broker_account_id) {
                throw new RuntimeException('ctrader_account_response_mismatch');
            }
            $snapshots[$account->id] = collect($result['position'] ?? [])->keyBy(fn (array $position): string => (string) $position['positionId'])->all();
            $pendingPositionIds[$account->id] = collect($result['order'] ?? [])->pluck('positionId')->filter()->map('strval')->all();
        }

        $this->reconcileUncertain($connection, $snapshots, $client, $leaseOwner);
        $rules = CopyRule::where('user_id', $connection->user_id)->whereIn('master_account_id', $accounts->keys())
            ->whereIn('follower_account_id', $accounts->keys())->orderBy('id')->get();
        foreach ($rules as $rule) {
            $master = $accounts[$rule->master_account_id];
            $follower = $accounts[$rule->follower_account_id];
            $sources = $snapshots[$master->id];
            foreach ($sources as $positionId => $source) {
                $observed = CTraderCopy::where('copy_rule_id', $rule->id)->where('master_position_id', (string) $positionId)->first();
                if (! $observed || ($observed->status === 'observing' && ! CTraderCommand::where('ctrader_copy_id', $observed->id)->exists())) {
                    if (in_array((string) $positionId, $pendingPositionIds[$master->id], true)) {
                        continue;
                    }
                    $this->observe($connection, $rule, $master, $follower, $source, $snapshots[$follower->id], $client, $leaseOwner, $observed);
                }
            }
            foreach (CTraderCopy::where('copy_rule_id', $rule->id)->whereNotNull('follower_position_id')->whereNotIn('status', ['closed', 'externally_closed'])->get() as $copy) {
                $this->follow($connection, $rule, $follower, $copy, $sources[$copy->master_position_id] ?? null, $snapshots[$follower->id], $client, $leaseOwner);
            }
        }
        $this->leases->renew($connection->id, $leaseOwner);
        CTraderConnection::whereKey($connection->id)->where('lease_owner', $leaseOwner)->where('status', '!=', 'revoked')
            ->update(['status' => 'connected', 'last_error' => null]);
    }

    private function observe(CTraderConnection $connection, CopyRule $rule, TradingAccount $master, TradingAccount $follower, array $source, array &$positions, DemoClientContract $client, string $leaseOwner, ?CTraderCopy $observed = null): void
    {
        $sourceSymbol = CTraderSymbol::where('trading_account_id', $master->id)->where('broker_symbol_id', (string) ($source['tradeData']['symbolId'] ?? ''))->first();
        $pair = $sourceSymbol ? $this->mapping->forSource($rule, $sourceSymbol->name) : null;
        $targetSymbol = $pair ? CTraderSymbol::where('trading_account_id', $follower->id)->where('name', $pair['follower'])->first() : null;
        $copy = $observed ?? CTraderCopy::create([
            'user_id' => $connection->user_id, 'copy_rule_id' => $rule->id, 'master_position_id' => (string) $source['positionId'],
            'symbol' => $sourceSymbol?->name ?? 'unknown', 'master_initial_volume' => (int) ($source['tradeData']['volume'] ?? 0),
            'status' => 'observing',
        ]);
        $copy->refresh();
        $openedAt = (int) ($source['tradeData']['openTimestamp'] ?? 0);
        $minimumTime = max((int) $rule->created_at->getTimestampMs(), now()->subSeconds((int) config('ctrader.max_event_age_seconds', 30))->getTimestampMs());
        $reason = null;
        if ($openedAt <= $minimumTime || $openedAt > now()->addSeconds(5)->getTimestampMs()) {
            $reason = 'stale_or_preexisting_position';
        } elseif (! $sourceSymbol || ! $sourceSymbol->enabled) {
            $reason = 'symbol_unavailable';
        } elseif (! $pair) {
            $reason = 'symbol_filtered';
        } elseif (! $targetSymbol || ! $targetSymbol->enabled) {
            $reason = 'symbol_unavailable';
        } elseif (! $sourceSymbol->details_at || ! $targetSymbol->details_at || $sourceSymbol->details_at->lt(now()->subSeconds((int) config('ctrader.symbol_max_age_seconds', 86400))) || $targetSymbol->details_at->lt(now()->subSeconds((int) config('ctrader.symbol_max_age_seconds', 86400)))) {
            $reason = 'symbol_metadata_expired';
        } elseif (! $this->mapping->compatible($sourceSymbol, $targetSymbol, $pair['canonical'])) {
            $reason = 'symbol_specification_mismatch';
        } elseif ($copy->master_initial_volume <= 0 || $this->positionSide($source) === null) {
            $reason = 'invalid_source_position';
        } elseif (($copy->source_broker_symbol_id !== null && $copy->source_broker_symbol_id !== $sourceSymbol->broker_symbol_id)
            || ($copy->target_broker_symbol_id !== null && $copy->target_broker_symbol_id !== $targetSymbol->broker_symbol_id)
            || ($copy->source_side !== null && $copy->source_side !== $this->positionSide($source))
            || ($copy->target_symbol !== null && $copy->target_symbol !== $targetSymbol->name)) {
            $reason = 'configuration_changed';
        }
        $reason ??= $this->openingPolicy->rejection($rule, $this->positionSide($source) === 1 ? 'buy' : 'sell');
        $reason ??= $rule->hasValidVolumeSizing() ? null : 'invalid_sizing_configuration';
        if ($reason) {
            $this->ignore($copy, $reason);

            return;
        }
        $copy->update(['source_broker_symbol_id' => $sourceSymbol->broker_symbol_id, 'target_broker_symbol_id' => $targetSymbol->broker_symbol_id,
            'target_symbol' => $targetSymbol->name, 'source_side' => $this->positionSide($source)]);
        $volume = $this->openingVolume($copy, $rule, $sourceSymbol, $targetSymbol);
        if ($volume === null) {
            $this->ignore($copy, 'broker_volume_limit');

            return;
        }
        $payload = ['ctidTraderAccountId' => (int) $follower->broker_account_id, 'symbolId' => (int) $targetSymbol->broker_symbol_id,
            'orderType' => 1, 'tradeSide' => $this->positionSide($source), 'volume' => $volume];
        $this->execute($connection, $rule, $follower, $copy, 'open', $payload, $positions, $client, $leaseOwner);
    }

    private function follow(CTraderConnection $connection, CopyRule $rule, TradingAccount $follower, CTraderCopy $copy, ?array $source, array &$positions, DemoClientContract $client, string $leaseOwner): void
    {
        if ($source && ! $this->sourceMatches($rule, $copy, $source)) {
            $this->identityMismatch($copy);

            return;
        }
        if (! $source) {
            CTraderCommand::where('ctrader_copy_id', $copy->id)->where('kind', 'amend')->whereIn('status', ['submitting', 'accepted', 'unknown'])
                ->update(['status' => 'superseded', 'error_code' => 'full_close_supersedes_protection', 'finished_at' => now()]);
        }
        if ($this->unresolved($copy)) {
            return;
        }
        $remote = $positions[$copy->follower_position_id] ?? null;
        if (! $remote) {
            $copy->update(['status' => $source ? 'externally_closed' : 'closed', 'follower_volume' => 0]);

            return;
        }
        if (! $this->positionMatches($copy, $remote)) {
            $this->identityMismatch($copy);

            return;
        }
        if (in_array($copy->status, ['closed', 'externally_closed'], true)) {
            return;
        }
        $currentVolume = (int) $remote['tradeData']['volume'];
        $copy->update(['follower_volume' => $currentVolume]);
        $symbol = CTraderSymbol::where('trading_account_id', $follower->id)->where('broker_symbol_id', $this->mapping->targetId($copy))->first();
        $sourceVolume = (int) ($source['tradeData']['volume'] ?? 0);
        if ($sourceVolume > $copy->master_initial_volume && $copy->status !== 'source_increased') {
            $copy->update(['status' => 'source_increased']);
            AuditEntry::create(['user_id' => $copy->user_id, 'action' => 'ctrader.source_volume_increased', 'context' => ['copy_id' => $copy->id, 'reason' => 'increment_not_copied']]);
        }
        $desiredVolume = $sourceVolume === 0 ? 0 : BigInteger::of($copy->follower_initial_volume)->multipliedBy($sourceVolume)->quotient($copy->master_initial_volume)->toInt();
        if ($symbol && $desiredVolume > 0) {
            $desiredVolume = intdiv($desiredVolume, $symbol->step_volume) * $symbol->step_volume;
        }
        if ($desiredVolume < $currentVolume) {
            $this->execute($connection, $rule, $follower, $copy, 'close', [
                'ctidTraderAccountId' => (int) $follower->broker_account_id, 'positionId' => (int) $copy->follower_position_id,
                'volume' => $currentVolume - $desiredVolume,
            ], $positions, $client, $leaseOwner);

            return;
        }
        if ($source && ! $this->protectionMatches($source, $remote)) {
            $payload = ['ctidTraderAccountId' => (int) $follower->broker_account_id, 'positionId' => (int) $copy->follower_position_id];
            foreach (['stopLoss', 'takeProfit'] as $field) {
                $payload[$field] = (float) ($source[$field] ?? 0);
            }
            $this->execute($connection, $rule, $follower, $copy, 'amend', $payload, $positions, $client, $leaseOwner);
        }
    }

    /** The durable submitting record commits BEFORE a single broker send. */
    private function execute(CTraderConnection $connection, CopyRule $rule, TradingAccount $follower, CTraderCopy $copy, string $kind, array $payload, array &$positions, DemoClientContract $client, string $leaseOwner): void
    {
        $queuedAtMs = now()->getTimestampMs();
        $this->leases->renew($connection->id, $leaseOwner);
        $command = DB::transaction(function () use ($connection, $rule, $follower, $copy, $kind, $payload, $positions, $leaseOwner, $queuedAtMs): ?CTraderCommand {
            $owner = User::whereKey($connection->user_id)->lockForUpdate()->firstOrFail();
            $currentConnection = CTraderConnection::whereKey($connection->id)->lockForUpdate()->firstOrFail();
            if ($currentConnection->lease_owner !== $leaseOwner || ! $currentConnection->lease_expires_at?->isFuture() || $currentConnection->status === 'revoked') {
                throw new RuntimeException('ctrader_worker_lease_lost');
            }
            if ($this->unresolved($copy)) {
                return null;
            }
            $currentRule = $rule->fresh();
            $currentFollower = $follower->fresh();
            $master = TradingAccount::findOrFail($rule->master_account_id);
            if ($currentFollower->mode !== 'ctrader_demo' || $master->mode !== 'ctrader_demo' || $currentFollower->ctrader_connection_id !== $connection->id || $master->ctrader_connection_id !== $connection->id) {
                throw new RuntimeException('ctrader_demo_scope_mismatch');
            }
            if ($kind === 'open') {
                $reason = $owner->admin_copy_paused ? 'admin_copy_pause' : ($owner->copy_paused ? 'global_pause' : (! $currentRule->enabled ? 'rule_disabled' : null));
                if ($currentFollower->status !== 'active' || $master->status !== 'active') {
                    $reason = 'account_paused';
                }
                $pair = $this->mapping->forSource($currentRule, $copy->symbol);
                $sourceSymbol = CTraderSymbol::where('trading_account_id', $master->id)->where('broker_symbol_id', $copy->source_broker_symbol_id)->first();
                $targetSymbol = CTraderSymbol::where('trading_account_id', $currentFollower->id)->where('broker_symbol_id', $this->mapping->targetId($copy))->first();
                if ($currentRule->user_id !== $connection->user_id || $currentRule->master_account_id !== $master->id || $currentRule->follower_account_id !== $currentFollower->id
                    || ! $pair || $pair['follower'] !== $this->mapping->target($copy)
                    || (string) ($payload['symbolId'] ?? '') !== $this->mapping->targetId($copy) || $this->positionSide(['tradeData' => $payload]) !== $this->mapping->side($copy)
                    || $sourceSymbol?->name !== $copy->symbol || $targetSymbol?->name !== $this->mapping->target($copy)) {
                    $reason = 'configuration_changed';
                }
                if ($pair && (! $sourceSymbol || ! $targetSymbol || ! $this->mapping->compatible($sourceSymbol, $targetSymbol, $pair['canonical']))) {
                    $reason ??= 'symbol_specification_mismatch';
                }
                $reason ??= $currentRule->hasValidVolumeSizing() ? null : 'invalid_sizing_configuration';
                if ($currentRule->fixed_volume_micros !== $rule->fixed_volume_micros
                    || ($currentRule->fixed_volume_micros === null && $currentRule->multiplier_bps !== $rule->multiplier_bps)) {
                    $reason ??= 'configuration_changed';
                }
                if ($reason === null && $this->openingVolume($copy, $currentRule, $sourceSymbol, $targetSymbol) !== (int) $payload['volume']) {
                    $reason = 'configuration_changed';
                }
                $reason ??= $this->openingPolicy->rejection($currentRule, $copy->source_side === 1 ? 'buy' : 'sell');
                $reason ??= $this->riskRejection($currentFollower, $copy, (int) $payload['volume'], $positions);
                if ($reason) {
                    $this->ignore($copy, $reason);

                    return null;
                }
            }
            $prior = CTraderCommand::where('ctrader_copy_id', $copy->id)->where('kind', $kind)->latest('id')->first();
            if ($prior?->status === 'rejected' && array_diff_assoc($payload, array_intersect_key($prior->payload, $payload)) === []) {
                return null;
            }
            if ($kind === 'open' && ($reason = $this->entitlements->reserve($owner->id, $currentRule->id, 'ctrader:copy:'.$copy->id.':open'))) {
                $this->ignore($copy, $reason);

                return null;
            }
            $uuid = (string) Str::uuid();
            if ($kind === 'open') {
                $payload['label'] = 'dk-'.$uuid;
                $payload['clientOrderId'] = $uuid;
            }

            return CTraderCommand::create([
                'user_id' => $owner->id, 'ctrader_connection_id' => $connection->id, 'ctrader_copy_id' => $copy->id,
                'command_id' => $uuid, 'kind' => $kind, 'payload' => $payload, 'status' => 'submitting',
                'requested_volume' => (int) ($payload['volume'] ?? 0), 'before_volume' => $copy->follower_volume,
                'sent_at' => now(), 'queued_at_ms' => $queuedAtMs, 'dispatched_at_ms' => now()->getTimestampMs(),
            ]);
        }, 3);
        if (! $command) {
            return;
        }
        try {
            $result = $client->request(match ($kind) {
                'open' => 2106, 'close' => 2111, 'amend' => 2110
            }, $command->payload, 2126, $command->command_id);
            if ((string) ($result['ctidTraderAccountId'] ?? '') !== (string) $follower->broker_account_id || empty($result['position']['positionId'])) {
                $this->identityMismatch($copy, $command);
                throw new RuntimeException('ctrader_execution_response_mismatch');
            }
            $position = $result['position'];
            if ($kind !== 'open' && (string) $position['positionId'] !== (string) $copy->follower_position_id) {
                $this->identityMismatch($copy, $command);
                throw new RuntimeException('ctrader_position_response_mismatch');
            }
            if (! $this->positionMatches($copy, $position, $command)) {
                $this->identityMismatch($copy, $command);
                throw new RuntimeException('ctrader_position_identity_mismatch');
            }
            $positionId = (string) $position['positionId'];
            $volume = in_array($position['positionStatus'] ?? null, [2, 'POSITION_STATUS_CLOSED'], true) ? 0 : (int) ($position['tradeData']['volume'] ?? 0);
            $this->complete($command, $copy, $positionId, $volume, $leaseOwner, (string) ($result['order']['orderId'] ?? ''));
            if ($volume > 0) {
                $positions[$positionId] = $position;
            } else {
                unset($positions[$positionId]);
            }
        } catch (AmbiguousResult $e) {
            $command->update(['status' => 'unknown', 'error_code' => 'execution_requires_reconciliation']);
            throw $e;
        } catch (ProtocolException $e) {
            $this->rejectCommand($command, $copy, $e->errorCode);
        } catch (Throwable $e) {
            $command->update(['status' => 'unknown', 'error_code' => $command->error_code === 'position_identity_mismatch' ? 'position_identity_mismatch' : 'execution_requires_reconciliation']);
            throw new AmbiguousResult($command->command_id);
        }
    }

    private function openingVolume(CTraderCopy $copy, CopyRule $rule, CTraderSymbol $sourceSymbol, CTraderSymbol $targetSymbol): ?int
    {
        if ($sourceSymbol->lot_size < 1 || $targetSymbol->lot_size < 1 || $targetSymbol->step_volume < 1
            || $targetSymbol->min_volume < 1 || $targetSymbol->max_volume < $targetSymbol->min_volume) {
            return null;
        }
        $volume = $rule->fixed_volume_micros === null
            ? BigInteger::of($copy->master_initial_volume)->multipliedBy($rule->multiplier_bps)
                ->multipliedBy($targetSymbol->lot_size)->quotient(BigInteger::of(10000)->multipliedBy($sourceSymbol->lot_size))
            : BigInteger::of($rule->fixed_volume_micros)->multipliedBy($targetSymbol->lot_size)->quotient(1000000);
        $volume = $volume->quotient($targetSymbol->step_volume)->multipliedBy($targetSymbol->step_volume);
        if ($volume->isLessThan($targetSymbol->min_volume) || $volume->isGreaterThan($targetSymbol->max_volume)) {
            return null;
        }

        return $volume->toInt();
    }

    private function riskRejection(TradingAccount $follower, CTraderCopy $copy, int $volume, array $positions): ?string
    {
        if ($reason = $this->positionLimit->rejection($follower, fn (int $maximum): int => $this->positionCount->occupied($follower, $copy->id, $positions, $maximum))) {
            return $reason;
        }
        $symbol = CTraderSymbol::where('trading_account_id', $follower->id)->where('broker_symbol_id', $this->mapping->targetId($copy))->first();
        if (! $symbol || $symbol->lot_size < 1) {
            return 'symbol_unavailable';
        }
        $orderMicros = BigInteger::of($volume)->multipliedBy(1000000)->quotient($symbol->lot_size)->toInt();
        if ($orderMicros > $follower->max_order_micros) {
            return 'max_order_exceeded';
        }
        $followerRuleIds = CopyRule::where('follower_account_id', $follower->id)->select('id');
        if (CTraderCommand::whereIn('ctrader_copy_id', CTraderCopy::whereIn('copy_rule_id', $followerRuleIds)->select('id'))->whereIn('status', ['submitting', 'accepted', 'unknown'])->exists()) {
            return 'follower_has_uncertain_execution';
        }
        $exposure = $orderMicros;
        foreach ($positions as $position) {
            $positionSymbol = CTraderSymbol::where('trading_account_id', $follower->id)->where('broker_symbol_id', (string) $position['tradeData']['symbolId'])->first();
            if (! $positionSymbol || $positionSymbol->lot_size < 1) {
                return 'exposure_symbol_unknown';
            }
            $positionMicros = BigInteger::of($position['tradeData']['volume'])->multipliedBy(1000000)->quotient($positionSymbol->lot_size)->toInt();
            $exposure += $positionMicros;
        }

        return $exposure > $follower->max_exposure_micros ? 'max_exposure_exceeded'
            : $this->symbolExposureLimit->rejection($follower, 0, function (int $budget) use ($volume, $positions, $symbol): int {
                $symbolExposure = BigInteger::of($volume);
                foreach ($positions as $position) {
                    if ((string) $position['tradeData']['symbolId'] === (string) $symbol->broker_symbol_id) {
                        $symbolExposure = $symbolExposure->plus($position['tradeData']['volume']);
                    }
                }

                // Return a threshold result, not converted exposure: native units preserve fractional micro-lots.
                return $symbolExposure->multipliedBy(1000000)->isGreaterThan(BigInteger::of($budget)->multipliedBy($symbol->lot_size)) ? $budget + 1 : 0;
            });
    }

    private function reconcileUncertain(CTraderConnection $connection, array $snapshots, DemoClientContract $client, string $leaseOwner): void
    {
        foreach (CTraderCommand::where('ctrader_connection_id', $connection->id)->whereIn('status', ['prepared', 'submitting', 'accepted', 'unknown'])->get() as $command) {
            $copy = CTraderCopy::findOrFail($command->ctrader_copy_id);
            $rule = CopyRule::findOrFail($copy->copy_rule_id);
            $positions = $snapshots[$rule->follower_account_id] ?? null;
            if ($positions === null) {
                continue;
            }
            $remote = null;
            if ($command->kind === 'open') {
                $matches = array_values(array_filter($positions, fn (array $candidate): bool => ($candidate['tradeData']['label'] ?? '') === 'dk-'.$command->command_id));
                if (count($matches) > 1 || (count($matches) === 1 && ! $this->positionMatches($copy, $matches[0], $command))) {
                    $this->identityMismatch($copy, $command);

                    continue;
                }
                $remote = $matches[0] ?? null;
                if ($remote) {
                    $volume = (int) $remote['tradeData']['volume'];
                    if ($volume >= $command->requested_volume || $this->terminalOpenOrder($client, $command, $copy, (string) $remote['positionId'])) {
                        $this->complete($command, $copy, (string) $remote['positionId'], $volume, $leaseOwner);

                        continue;
                    }
                } else {
                    $history = $client->request(2175, [
                        'ctidTraderAccountId' => (int) $command->payload['ctidTraderAccountId'],
                        'fromTimestamp' => $command->sent_at->subMinute()->getTimestampMs(), 'toTimestamp' => now()->getTimestampMs(),
                    ], 2176);
                    $orders = array_values(array_filter($history['order'] ?? [], fn (array $order): bool => ($order['clientOrderId'] ?? null) === $command->command_id));
                    if ((string) ($history['ctidTraderAccountId'] ?? '') !== (string) $command->payload['ctidTraderAccountId'] || count($orders) > 1) {
                        $this->identityMismatch($copy, $command);

                        continue;
                    }
                    foreach ($orders as $order) {
                        if (! $this->orderMatches($copy, $order, $copy->follower_position_id ?? $command->broker_position_id)) {
                            $this->identityMismatch($copy, $command);

                            continue 2;
                        }
                        $status = $order['orderStatus'] ?? null;
                        if (in_array($status, [3, 4, 5, 'ORDER_STATUS_REJECTED', 'ORDER_STATUS_EXPIRED', 'ORDER_STATUS_CANCELLED'], true) && (int) ($order['executedVolume'] ?? 0) === 0) {
                            $this->rejectCommand($command, $copy, 'terminal_order_not_filled');

                            continue 2;
                        }
                        if (in_array($status, [2, 'ORDER_STATUS_FILLED'], true) && ! empty($order['positionId']) && ! isset($positions[(string) $order['positionId']])) {
                            $this->complete($command, $copy, (string) $order['positionId'], 0, $leaseOwner, (string) $order['orderId']);

                            continue 2;
                        }
                    }
                }
            } else {
                if ($this->mapping->targetId($copy) === null || $this->mapping->side($copy) === null) {
                    $this->identityMismatch($copy, $command);

                    continue;
                }
                $remote = $positions[$copy->follower_position_id] ?? null;
                if ($remote && ! $this->positionMatches($copy, $remote, $command)) {
                    $this->identityMismatch($copy, $command);

                    continue;
                }
                $volume = (int) ($remote['tradeData']['volume'] ?? 0);
                if (($command->kind === 'close' && $volume <= $command->before_volume - $command->requested_volume)
                    || ($command->kind === 'amend' && $remote && $this->protectionMatches($command->payload, $remote))) {
                    $this->complete($command, $copy, (string) $copy->follower_position_id, $volume, $leaseOwner);

                    continue;
                }
            }
            $command->update(['status' => 'unknown', 'error_code' => $command->error_code === 'position_identity_mismatch' ? 'position_identity_mismatch' : 'execution_requires_reconciliation']);
        }
    }

    private function terminalOpenOrder(DemoClientContract $client, CTraderCommand $command, CTraderCopy $copy, string $positionId): bool
    {
        $history = $client->request(2183, ['ctidTraderAccountId' => (int) $command->payload['ctidTraderAccountId'], 'positionId' => (int) $positionId], 2184);
        $orders = array_values(array_filter($history['order'] ?? [], fn (array $order): bool => ($order['clientOrderId'] ?? null) === $command->command_id));
        if ((string) ($history['ctidTraderAccountId'] ?? '') !== (string) $command->payload['ctidTraderAccountId'] || count($orders) > 1) {
            $this->identityMismatch($copy, $command);

            return false;
        }
        foreach ($orders as $order) {
            if (! $this->orderMatches($copy, $order, $positionId)) {
                $this->identityMismatch($copy, $command);

                return false;
            }
            if (in_array($order['orderStatus'] ?? null, [2, 3, 4, 5, 'ORDER_STATUS_FILLED', 'ORDER_STATUS_REJECTED', 'ORDER_STATUS_EXPIRED', 'ORDER_STATUS_CANCELLED'], true)) {
                return true;
            }
        }

        return false;
    }

    private function sourceMatches(CopyRule $rule, CTraderCopy $copy, array $position): bool
    {
        if ($this->positionSide($position) !== $this->mapping->side($copy)) {
            return false;
        }
        $sourceId = (string) ($position['tradeData']['symbolId'] ?? '');
        if ($copy->source_broker_symbol_id !== null) {
            return $sourceId === $copy->source_broker_symbol_id;
        }

        $symbol = CTraderSymbol::where('trading_account_id', $rule->master_account_id)->where('broker_symbol_id', $sourceId)->first(['name']);

        return $symbol?->name === $copy->symbol;
    }

    private function positionMatches(CTraderCopy $copy, array $position, ?CTraderCommand $command = null): bool
    {
        $expectedId = $copy->follower_position_id ?? $command?->broker_position_id;
        $symbolId = $this->mapping->targetId($copy);
        $side = $this->mapping->side($copy);

        return $symbolId !== null && $side !== null
            && preg_match('/^[1-9][0-9]{0,18}$/D', (string) ($position['positionId'] ?? '')) === 1
            && (string) ($position['tradeData']['symbolId'] ?? '') === $symbolId
            && $this->positionSide($position) === $side
            && ($command?->kind !== 'open' || ($position['tradeData']['label'] ?? null) === 'dk-'.$command->command_id)
            && ($expectedId === null || (string) ($position['positionId'] ?? '') === $expectedId);
    }

    private function orderMatches(CTraderCopy $copy, array $order, ?string $positionId = null): bool
    {
        $symbolId = $this->mapping->targetId($copy);
        $side = $this->mapping->side($copy);

        return $symbolId !== null && $side !== null
            && (string) ($order['tradeData']['symbolId'] ?? '') === $symbolId
            && $this->positionSide($order) === $side
            && ($positionId === null || (string) ($order['positionId'] ?? '') === $positionId);
    }

    private function positionSide(array $position): ?int
    {
        return match ($position['tradeData']['tradeSide'] ?? null) {
            1, '1', 'BUY' => 1,
            2, '2', 'SELL' => 2,
            default => null,
        };
    }

    private function identityMismatch(CTraderCopy $copy, ?CTraderCommand $command = null): void
    {
        if ($copy->status !== 'needs_review') {
            AuditEntry::create(['user_id' => $copy->user_id, 'action' => 'ctrader.position_identity_mismatch', 'context' => ['copy_id' => $copy->id]]);
        }
        $copy->update(['status' => 'needs_review']);
        $command?->update(['status' => 'unknown', 'error_code' => 'position_identity_mismatch']);
    }

    private function complete(CTraderCommand $command, CTraderCopy $copy, string $positionId, int $volume, string $leaseOwner, string $orderId = ''): void
    {
        DB::transaction(function () use ($command, $copy, $positionId, $volume, $leaseOwner, $orderId): void {
            User::whereKey($copy->user_id)->lockForUpdate()->firstOrFail();
            $command->refresh();
            if ($command->status === 'filled') {
                return;
            }
            $connection = CTraderConnection::whereKey($command->ctrader_connection_id)->lockForUpdate()->firstOrFail();
            if ($connection->lease_owner !== $leaseOwner || ! $connection->lease_expires_at?->isFuture()) {
                CTraderCommand::whereKey($command->id)->where('status', '!=', 'filled')
                    ->update(['status' => 'unknown', 'broker_position_id' => $positionId, 'broker_order_id' => $orderId ?: null, 'error_code' => 'worker_lease_lost_after_send']);

                return;
            }
            $command->update(['status' => 'filled', 'broker_position_id' => $positionId, 'broker_order_id' => $orderId ?: null, 'error_code' => null, 'finished_at' => now(),
                'confirmed_at_ms' => $command->confirmed_at_ms ?? now()->getTimestampMs()]);
            $attributes = ['follower_position_id' => $positionId, 'follower_volume' => $volume, 'status' => $volume > 0 ? 'open' : 'closed'];
            if ($command->kind === 'open') {
                $attributes['follower_initial_volume'] = $volume;
                $this->entitlements->consume($copy->user_id, 'ctrader:copy:'.$copy->id.':open');
            }
            $copy->update($attributes);
        }, 3);
    }

    private function rejectCommand(CTraderCommand $command, CTraderCopy $copy, string $reason): void
    {
        DB::transaction(function () use ($command, $copy, $reason): void {
            User::whereKey($copy->user_id)->lockForUpdate()->firstOrFail();
            $command->refresh();
            if (in_array($command->status, ['filled', 'superseded'], true)) {
                return;
            }
            $command->update(['status' => 'rejected', 'error_code' => $reason, 'finished_at' => now()]);
            if ($command->kind === 'open') {
                $copy->update(['status' => 'rejected']);
                $this->entitlements->release($copy->user_id, 'ctrader:copy:'.$copy->id.':open');
            }
        }, 3);
    }

    private function protectionMatches(array $source, array $target): bool
    {
        foreach (['stopLoss', 'takeProfit'] as $field) {
            if (sprintf('%.8f', $source[$field] ?? 0) !== sprintf('%.8f', $target[$field] ?? 0)) {
                return false;
            }
        }

        return true;
    }

    private function unresolved(CTraderCopy $copy): bool
    {
        return CTraderCommand::where('ctrader_copy_id', $copy->id)->whereIn('status', ['prepared', 'submitting', 'accepted', 'unknown'])->exists();
    }

    private function ignore(CTraderCopy $copy, string $reason): void
    {
        $copy->update(['status' => 'ignored']);
        AuditEntry::create(['user_id' => $copy->user_id, 'action' => 'ctrader.copy_ignored', 'context' => ['copy_id' => $copy->id, 'reason' => $reason]]);
    }
}
