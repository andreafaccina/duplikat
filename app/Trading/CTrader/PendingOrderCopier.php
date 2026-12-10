<?php

namespace App\Trading\CTrader;

use App\Models\AuditEntry;
use App\Models\CopyRule;
use App\Models\CTraderCommand;
use App\Models\CTraderConnection;
use App\Models\CTraderCopy;
use App\Models\CTraderPendingOrder;
use App\Models\CTraderSymbol;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Trading\OpeningPolicy;
use App\Trading\PositionLimit;
use App\Trading\SymbolExposureLimit;
use App\Trading\TradingEnvironment;
use App\Trading\VolumeSizer;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PendingOrderCopier
{
    public function __construct(private ConnectionLease $leases, private Entitlements $entitlements, private CTraderSymbolMapping $mapping,
        private VolumeSizer $sizer, private PositionLimit $positionLimit, private CTraderPositionLimit $positionCount,
        private SymbolExposureLimit $symbolExposure, private OpeningPolicy $openingPolicy) {}

    /**
     * Current broker snapshots are keyed by local account ID. Broker requests always run outside transactions.
     * The caller skips placeholder order-* copies in its market reconciliation and following loops.
     *
     * @return list<int> Masters whose new market observations must wait for an unambiguous handoff.
     */
    public function cycle(CTraderConnection $connection, Collection $accounts, array $snapshots, array $orders, DemoClientContract $client, string $leaseOwner): array
    {
        $blocked = [];
        $rules = CopyRule::where('user_id', $connection->user_id)->whereIn('master_account_id', $accounts->keys())
            ->whereIn('follower_account_id', $accounts->keys())->get()->keyBy('id');
        $pending = CTraderPendingOrder::where('user_id', $connection->user_id)->whereIn('copy_rule_id', $rules->keys())
            ->whereNotIn('status', ['finished', 'handed_off'])->with(['copy', 'placeCommand'])->orderBy('id')->limit(1000)->get();
        foreach ($pending as $record) {
            $rule = $rules->get($record->copy_rule_id);
            $master = $accounts->get($rule->master_account_id);
            $follower = $accounts->get($rule->follower_account_id);
            if (! $this->scope($connection, $master, $follower) || ! isset($snapshots[$master->id], $snapshots[$follower->id], $orders[$master->id], $orders[$follower->id])) {
                $blocked[] = $rule->master_account_id;

                continue;
            }
            if ($this->reconcile($connection, $record, $rule, $master, $follower, $snapshots, $orders, $client, $leaseOwner)) {
                $blocked[] = $master->id;
            }
        }
        if (! config('ctrader.copy_pending_orders', false)) {
            return array_values(array_unique($blocked));
        }
        foreach ($rules as $rule) {
            $master = $accounts->get($rule->master_account_id);
            $follower = $accounts->get($rule->follower_account_id);
            if (! $this->scope($connection, $master, $follower) || ! isset($snapshots[$follower->id], $orders[$master->id]) || ! is_array($orders[$master->id])) {
                continue;
            }
            foreach (array_slice($orders[$master->id], 0, 1000) as $source) {
                $sourceId = is_array($source) ? $this->identifier($source['orderId'] ?? null) : null;
                if ($sourceId === null || $this->status($source) !== 1 || $this->executed($source) !== 0 || ! empty($source['positionId'])
                    || CTraderPendingOrder::where('copy_rule_id', $rule->id)->where('source_order_id', $sourceId)->exists()) {
                    continue;
                }
                $prepared = $this->prepare($connection, $rule, $master, $follower, $source, $snapshots[$follower->id], $leaseOwner);
                if ($prepared !== null) {
                    $this->send($connection, $prepared, $prepared->placeCommand, $follower, $client, $leaseOwner);
                    $blocked[] = $master->id;
                }
            }
        }

        return array_values(array_unique($blocked));
    }

    private function prepare(CTraderConnection $connection, CopyRule $rule, TradingAccount $master, TradingAccount $follower, array $source, array $positions, string $leaseOwner): ?CTraderPendingOrder
    {
        return DB::transaction(function () use ($connection, $rule, $master, $follower, $source, $positions, $leaseOwner): ?CTraderPendingOrder {
            $owner = $this->fence($connection, $leaseOwner);
            $rule->refresh();
            $master->refresh();
            $follower->refresh();
            $openedAt = $this->integer($source['tradeData']['openTimestamp'] ?? null);
            if (! config('ctrader.copy_pending_orders', false) || ! $this->scope($connection, $master, $follower)
                || ! $this->enabled($owner, $rule, $master, $follower) || $openedAt === null
                || $openedAt <= max($rule->created_at->getTimestampMs(), now()->subSeconds((int) config('ctrader.max_event_age_seconds', 30))->getTimestampMs())
                || $openedAt > now()->addSeconds(5)->getTimestampMs()) {
                return null;
            }
            $payload = $this->payload($rule, $master, $follower, $source);
            if ($payload === null || $this->risk($follower, $payload, $positions) !== null
                || CTraderCopy::where('copy_rule_id', $rule->id)->where('master_position_id', 'order-'.$source['orderId'])->exists()) {
                return null;
            }
            $copy = CTraderCopy::create(['user_id' => $owner->id, 'copy_rule_id' => $rule->id, 'master_position_id' => 'order-'.$source['orderId'],
                'symbol' => $payload['_source_name'], 'target_symbol' => $payload['_target_name'], 'source_broker_symbol_id' => (string) $source['tradeData']['symbolId'],
                'target_broker_symbol_id' => (string) $payload['symbolId'], 'source_side' => $payload['tradeSide'],
                'master_initial_volume' => (int) $source['tradeData']['volume'], 'status' => 'pending_order']);
            if (($reason = $this->entitlements->reserve($owner->id, $rule->id, 'ctrader:copy:'.$copy->id.':open')) !== null) {
                $copy->update(['status' => 'ignored']);
                AuditEntry::create(['user_id' => $owner->id, 'action' => 'ctrader.pending_ignored', 'context' => ['copy_id' => $copy->id, 'reason' => $reason]]);

                return null;
            }
            unset($payload['_source_name'], $payload['_target_name'], $payload['_lot_size']);
            $uuid = (string) Str::uuid();
            $payload['label'] = 'dk-'.$uuid;
            $payload['clientOrderId'] = $uuid;
            $command = CTraderCommand::create(['user_id' => $owner->id, 'ctrader_connection_id' => $connection->id, 'ctrader_copy_id' => $copy->id,
                'command_id' => $uuid, 'kind' => 'open', 'payload' => $payload, 'status' => 'submitting', 'requested_volume' => $payload['volume'],
                'sent_at' => now(), 'queued_at_ms' => now()->getTimestampMs(), 'dispatched_at_ms' => now()->getTimestampMs()]);

            return CTraderPendingOrder::create(['user_id' => $owner->id, 'copy_rule_id' => $rule->id, 'ctrader_copy_id' => $copy->id,
                'place_command_id' => $command->id, 'follower_account_id' => $follower->id, 'source_order_id' => (string) $source['orderId'], 'source_order' => $source]);
        }, 3);
    }

    private function reconcile(CTraderConnection $connection, CTraderPendingOrder $record, CopyRule $rule, TradingAccount $master, TradingAccount $follower,
        array $snapshots, array $orders, DemoClientContract $client, string $leaseOwner): bool
    {
        $source = $this->brokerOrder($connection, $master, $record->source_order_id, $orders[$master->id], $client, $leaseOwner);
        $target = $this->targetOrder($connection, $record, $follower, $orders[$follower->id], $client, $leaseOwner);
        if ($source !== null && ! $this->sourceMatches($record, $source)) {
            $this->review($connection, $record, 'source_order_identity_mismatch', $leaseOwner);

            return true;
        }
        if ($target !== null && ! $this->targetMatches($record, $target)) {
            $this->review($connection, $record, 'target_order_identity_mismatch', $leaseOwner);

            return true;
        }
        if ($target === null) {
            if ($record->placeCommand->status === 'rejected' && $source !== null && $this->status($source) !== 1) {
                return ! $this->finish($connection, $record, $source, null, $snapshots, $leaseOwner);
            }

            return true;
        }
        $this->recordTarget($connection, $record, $target, $leaseOwner);
        $record->refresh();
        $pendingCommand = CTraderCommand::where('ctrader_copy_id', $record->ctrader_copy_id)->whereIn('kind', ['pending_amend', 'pending_cancel'])
            ->whereIn('status', ['submitting', 'accepted', 'unknown'])->latest('id')->first();
        if ($pendingCommand !== null) {
            if (($pendingCommand->kind === 'pending_cancel' && $this->status($target) !== 1)
                || ($pendingCommand->kind === 'pending_amend' && ($this->status($target) !== 1 || $this->parametersMatch($pendingCommand->payload, $target)))) {
                $this->confirmOperation($connection, $pendingCommand, $leaseOwner, $pendingCommand->kind === 'pending_cancel'
                    ? $this->status($target) !== 5 : ! $this->parametersMatch($pendingCommand->payload, $target));
            } else {
                return true;
            }
        }
        if ($source === null) {
            if (! config('ctrader.copy_pending_orders', false) && $this->status($target) === 1) {
                $this->operate($connection, $record, $follower, 'pending_cancel', ['ctidTraderAccountId' => (int) $follower->broker_account_id, 'orderId' => (int) $record->target_order_id], $client, $leaseOwner);
            }

            return true;
        }
        $sourceStatus = $this->status($source);
        $targetStatus = $this->status($target);
        if ($sourceStatus !== 1 && $targetStatus !== 1) {
            return ! $this->finish($connection, $record, $source, $target, $snapshots, $leaseOwner);
        }
        $sourceExecuted = $this->executed($source);
        $intent = $this->payload($rule, $master, $follower, $source);
        $cancel = ! config('ctrader.copy_pending_orders', false) || ! $this->enabled(User::findOrFail($connection->user_id), $rule->fresh(), $master->fresh(), $follower->fresh())
            || ($sourceStatus !== 1 && ($sourceExecuted === 0 || ! isset($snapshots[$master->id][(string) ($source['positionId'] ?? '')])))
            || ($sourceStatus !== 1 && $sourceExecuted !== $this->integer($source['tradeData']['volume'] ?? null))
            || ($sourceStatus === 1 && $sourceExecuted > 0) || ($targetStatus === 1 && $this->executed($target) > 0)
            || $intent === null || ($targetStatus === 1 && $this->risk($follower, $intent, $snapshots[$follower->id], $record->ctrader_copy_id) !== null);
        if ($targetStatus === 1 && $cancel) {
            $this->operate($connection, $record, $follower, 'pending_cancel', ['ctidTraderAccountId' => (int) $follower->broker_account_id, 'orderId' => (int) $record->target_order_id], $client, $leaseOwner);

            return true;
        }
        if ($sourceStatus === 1 && $targetStatus === 1 && $sourceExecuted === 0 && $this->executed($target) === 0) {
            $desired = $this->payload($rule, $master, $follower, $source);
            if ($desired === null || $source['tradeData']['symbolId'] != $record->source_order['tradeData']['symbolId']
                || ! $this->sameTimeInForce($desired, $target)) {
                $this->operate($connection, $record, $follower, 'pending_cancel', ['ctidTraderAccountId' => (int) $follower->broker_account_id, 'orderId' => (int) $record->target_order_id], $client, $leaseOwner);
            } elseif (! $this->parametersMatch($desired, $target)) {
                $amend = array_intersect_key($desired, array_flip(['ctidTraderAccountId', 'volume', 'limitPrice', 'stopPrice', 'stopLoss', 'takeProfit', 'expirationTimestamp']));
                $amend['orderId'] = (int) $record->target_order_id;
                $this->operate($connection, $record, $follower, 'pending_amend', $amend, $client, $leaseOwner, $source, $snapshots[$follower->id]);
            }
        }

        return $sourceStatus !== 1 || $sourceExecuted > 0 || $this->executed($target) > 0;
    }

    private function payload(CopyRule $rule, TradingAccount $master, TradingAccount $follower, array $source): ?array
    {
        try {
            $type = match ($source['orderType'] ?? null) {
                2, 'LIMIT' => 2, 3, 'STOP' => 3, default => null
            };
            $time = match ($source['timeInForce'] ?? null) {
                1, 'GOOD_TILL_DATE' => 1, 2, 'GOOD_TILL_CANCEL' => 2, default => null
            };
            $side = $this->side($source);
            $volume = $this->integer($source['tradeData']['volume'] ?? null);
            if ($type === null || $time === null || $side === null || $volume === null || $volume < 1
                || ! $rule->hasValidVolumeSizing() || $rule->risk_policy !== null || $follower->risk_limits !== null
                || ($rule->opening_policy['windows'] ?? null) !== null || $this->openingPolicy->rejection($rule, $side === 1 ? 'buy' : 'sell') !== null
                || ($source['guaranteedStopLoss'] ?? false) !== false || ($source['trailingStopLoss'] ?? false) !== false
                || ! empty($source['relativeStopLoss']) || ! empty($source['relativeTakeProfit']) || ! empty($source['closingOrder'])
                || ! in_array($source['stopTriggerMethod'] ?? null, [null, 1, 'TRADE'], true)) {
                return null;
            }
            $sourceSymbol = CTraderSymbol::where('trading_account_id', $master->id)->where('broker_symbol_id', (string) ($source['tradeData']['symbolId'] ?? ''))->first();
            $pair = $sourceSymbol ? $this->mapping->forSource($rule, $sourceSymbol->name) : null;
            $target = $pair ? CTraderSymbol::where('trading_account_id', $follower->id)->where('name', $pair['follower'])->get()
                ->first(fn (CTraderSymbol $symbol): bool => $symbol->name === $pair['follower']) : null;
            if ($sourceSymbol === null || $target === null || ! $this->validSpecification($sourceSymbol) || ! $this->validSpecification($target)
                || ! $this->mapping->compatible($sourceSymbol, $target, $pair['canonical'])
                || $sourceSymbol->digits === null || $sourceSymbol->digits !== $target->digits || $sourceSymbol->lot_size < 1 || $target->lot_size < 1
                || $target->step_volume < 1 || $target->min_volume < 1 || $target->max_volume < $target->min_volume) {
                return null;
            }
            $sized = $this->sizer->cTrader($volume, $rule->multiplier_bps, $rule->fixed_volume_micros, $sourceSymbol->lot_size, $target->lot_size, $target->step_volume)['rounded'];
            if ($sized->isLessThan($target->min_volume) || $sized->isGreaterThan($target->max_volume) || $sized->isGreaterThan(PHP_INT_MAX)) {
                return null;
            }
            $priceField = $type === 2 ? 'limitPrice' : 'stopPrice';
            $price = $this->price($source[$priceField] ?? null, $target->digits, positive: true);
            $stop = $this->price($source['stopLoss'] ?? 0, $target->digits);
            $profit = $this->price($source['takeProfit'] ?? 0, $target->digits);
            if ($price === null || $stop === null || $profit === null) {
                return null;
            }
            $payload = ['ctidTraderAccountId' => (int) $follower->broker_account_id, 'symbolId' => (int) $target->broker_symbol_id,
                'orderType' => $type, 'tradeSide' => $side, 'volume' => $sized->toInt(), 'timeInForce' => $time,
                $priceField => $price, 'stopLoss' => $stop, 'takeProfit' => $profit,
                '_source_name' => $sourceSymbol->name, '_target_name' => $target->name, '_lot_size' => $target->lot_size];
            if ($time === 1) {
                $expiry = $this->integer($source['expirationTimestamp'] ?? null);
                if ($expiry === null || $expiry <= now()->getTimestampMs() || $expiry > 2147483646000) {
                    return null;
                }
                $payload['expirationTimestamp'] = $expiry;
            }

            return $payload;
        } catch (Throwable) {
            return null;
        }
    }

    private function risk(TradingAccount $follower, array $payload, array $positions, int $excludedCopyId = 0): ?string
    {
        $symbol = CTraderSymbol::where('trading_account_id', $follower->id)->where('broker_symbol_id', (string) $payload['symbolId'])->first();
        if ($symbol === null || $symbol->lot_size < 1) {
            return 'symbol_unavailable';
        }
        $rules = CopyRule::where('user_id', $follower->user_id)->where('follower_account_id', $follower->id)->select('id');
        if (CTraderCommand::whereIn('ctrader_copy_id', CTraderCopy::whereIn('copy_rule_id', $rules)->select('id'))->where('ctrader_copy_id', '!=', $excludedCopyId)
            ->whereIn('status', ['prepared', 'submitting', 'submitted', 'accepted', 'partially_filled', 'unknown'])->exists()) {
            return 'follower_has_uncertain_execution';
        }
        $count = $this->positionLimit->rejection($follower, fn (int $maximum): int => $this->positionCount->occupied($follower, $excludedCopyId, $positions, $maximum));
        if ($count !== null) {
            return $count;
        }
        $micros = BigInteger::of($payload['volume'])->multipliedBy(1000000)->quotient($symbol->lot_size);
        if ($micros->isGreaterThan($follower->max_order_micros)) {
            return 'max_order_exceeded';
        }
        $exposure = $micros;
        $sameSymbol = BigInteger::of($payload['volume']);
        foreach ($positions as $position) {
            $positionVolume = $this->integer($position['tradeData']['volume'] ?? null);
            $spec = CTraderSymbol::where('trading_account_id', $follower->id)->where('broker_symbol_id', (string) ($position['tradeData']['symbolId'] ?? ''))->first();
            if ($positionVolume === null || $positionVolume < 1 || $spec === null || $spec->lot_size < 1) {
                return 'exposure_symbol_unknown';
            }
            $exposure = $exposure->plus(BigInteger::of($positionVolume)->multipliedBy(1000000)->quotient($spec->lot_size));
            if ($spec->broker_symbol_id === $symbol->broker_symbol_id) {
                $sameSymbol = $sameSymbol->plus($positionVolume);
            }
        }

        return $exposure->isGreaterThan($follower->max_exposure_micros) ? 'max_exposure_exceeded'
            : $this->symbolExposure->rejection($follower, 0, fn (int $budget): int => $sameSymbol->multipliedBy(1000000)
                ->isGreaterThan(BigInteger::of($budget)->multipliedBy($symbol->lot_size)) ? $budget + 1 : 0);
    }

    private function operate(CTraderConnection $connection, CTraderPendingOrder $record, TradingAccount $follower, string $kind, array $payload,
        DemoClientContract $client, string $leaseOwner, ?array $source = null, array $positions = []): void
    {
        $command = DB::transaction(function () use ($connection, $record, $follower, $kind, $payload, $leaseOwner, $source, $positions): ?CTraderCommand {
            $owner = $this->fence($connection, $leaseOwner);
            $record->refresh();
            if (in_array($record->status, ['finished', 'handed_off'], true) || $record->target_order_id === null) {
                return null;
            }
            $prior = CTraderCommand::where('ctrader_copy_id', $record->ctrader_copy_id)->whereIn('kind', ['pending_amend', 'pending_cancel'])->latest('id')->first();
            if ($prior !== null && (in_array($prior->status, ['submitting', 'accepted', 'unknown'], true)
                || ($prior->kind === $kind && $prior->status === 'rejected' && $prior->payload === $payload))) {
                return null;
            }
            if ($kind === 'pending_amend') {
                $rule = $record->rule()->firstOrFail();
                $master = TradingAccount::findOrFail($rule->master_account_id);
                $follower->refresh();
                if (! $this->enabled($owner, $rule, $master, $follower) || ! config('ctrader.copy_pending_orders', false)
                    || $this->risk($follower, ['symbolId' => $record->copy->target_broker_symbol_id, ...$payload], $positions, $record->ctrader_copy_id) !== null) {
                    return null;
                }
                $record->update(['source_order' => $source]);
            }
            $uuid = (string) Str::uuid();

            return CTraderCommand::create(['user_id' => $owner->id, 'ctrader_connection_id' => $connection->id, 'ctrader_copy_id' => $record->ctrader_copy_id,
                'command_id' => $uuid, 'kind' => $kind, 'payload' => $payload, 'status' => 'submitting', 'requested_volume' => (int) ($payload['volume'] ?? 0),
                'sent_at' => now(), 'queued_at_ms' => now()->getTimestampMs(), 'dispatched_at_ms' => now()->getTimestampMs()]);
        }, 3);
        if ($command !== null) {
            $this->send($connection, $record, $command, $follower, $client, $leaseOwner);
        }
    }

    private function send(CTraderConnection $connection, CTraderPendingOrder $record, CTraderCommand $command, TradingAccount $follower, DemoClientContract $client, string $leaseOwner): void
    {
        $this->leases->renew($connection->id, $leaseOwner);
        try {
            $response = $client->request(match ($command->kind) {
                'open' => 2106, 'pending_amend' => 2109, 'pending_cancel' => 2108
            }, $command->payload, 2126, $command->command_id);
            $order = $response['order'] ?? null;
            if ((string) ($response['ctidTraderAccountId'] ?? '') !== (string) $follower->broker_account_id || ! is_array($order) || ! $this->targetMatches($record, $order)) {
                throw new RuntimeException('pending_execution_identity_mismatch');
            }
            $this->recordTarget($connection, $record, $order, $leaseOwner);
            if ($command->kind !== 'open' && (($command->kind === 'pending_cancel' && $this->status($order) !== 1)
                || ($command->kind === 'pending_amend' && ($this->status($order) !== 1 || $this->parametersMatch($command->payload, $order))))) {
                $this->confirmOperation($connection, $command, $leaseOwner, $command->kind === 'pending_cancel'
                    ? $this->status($order) !== 5 : ! $this->parametersMatch($command->payload, $order));
            } elseif ($command->kind !== 'open') {
                $command->update(['status' => 'unknown', 'error_code' => 'pending_requires_reconciliation']);
            }
        } catch (ProtocolException $exception) {
            DB::transaction(function () use ($connection, $record, $command, $leaseOwner, $exception): void {
                $this->fence($connection, $leaseOwner);
                $command->update(['status' => 'rejected', 'error_code' => $exception->errorCode, 'finished_at' => now()]);
                if ($command->kind === 'open') {
                    $this->entitlements->release($record->user_id, 'ctrader:copy:'.$record->ctrader_copy_id.':open');
                }
                $record->update(['last_error' => $exception->errorCode]);
            }, 3);
        } catch (Throwable $exception) {
            CTraderCommand::whereKey($command->id)->whereNotIn('status', ['filled', 'rejected', 'superseded'])
                ->update(['status' => 'unknown', 'error_code' => str_contains($exception->getMessage(), 'identity_mismatch') ? 'pending_identity_mismatch' : 'pending_requires_reconciliation']);
        }
    }

    private function brokerOrder(CTraderConnection $connection, TradingAccount $account, string $id, array $orders, DemoClientContract $client, string $leaseOwner): ?array
    {
        $matches = array_values(array_filter($orders, fn (mixed $order): bool => is_array($order) && (string) ($order['orderId'] ?? '') === $id));
        if (count($matches) === 1) {
            return $matches[0];
        }
        if (count($matches) > 1) {
            return null;
        }
        $this->leases->renew($connection->id, $leaseOwner);
        try {
            $result = $client->request(2181, ['ctidTraderAccountId' => (int) $account->broker_account_id, 'orderId' => (int) $id], 2182);

            return (string) ($result['ctidTraderAccountId'] ?? '') === (string) $account->broker_account_id && is_array($result['order'] ?? null)
                && (string) ($result['order']['orderId'] ?? '') === $id ? $result['order'] : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function targetOrder(CTraderConnection $connection, CTraderPendingOrder $record, TradingAccount $follower, array $orders, DemoClientContract $client, string $leaseOwner): ?array
    {
        if ($record->target_order_id !== null) {
            return $this->brokerOrder($connection, $follower, $record->target_order_id, $orders, $client, $leaseOwner);
        }
        if ($record->placeCommand->status === 'rejected') {
            return null;
        }
        $uuid = $record->placeCommand->command_id;
        $matches = array_values(array_filter($orders, fn (mixed $order): bool => is_array($order) && ($order['clientOrderId'] ?? null) === $uuid));
        if (count($matches) === 1) {
            return $matches[0];
        }
        if (count($matches) > 1) {
            return null;
        }
        $this->leases->renew($connection->id, $leaseOwner);
        try {
            $result = $client->request(2175, ['ctidTraderAccountId' => (int) $follower->broker_account_id,
                'fromTimestamp' => $record->placeCommand->sent_at->subMinute()->getTimestampMs(), 'toTimestamp' => now()->getTimestampMs()], 2176);
            if ((string) ($result['ctidTraderAccountId'] ?? '') !== (string) $follower->broker_account_id || ($result['hasMore'] ?? true) !== false || ! is_array($result['order'] ?? null)) {
                return null;
            }
            $matches = array_values(array_filter($result['order'], fn (mixed $order): bool => is_array($order) && ($order['clientOrderId'] ?? null) === $uuid));

            return count($matches) === 1 ? $matches[0] : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function recordTarget(CTraderConnection $connection, CTraderPendingOrder $record, array $target, string $leaseOwner): void
    {
        DB::transaction(function () use ($connection, $record, $target, $leaseOwner): void {
            $this->fence($connection, $leaseOwner);
            $record->refresh();
            if (! $this->targetMatches($record, $target)) {
                throw new RuntimeException('pending_execution_identity_mismatch');
            }
            $record->update(['target_order_id' => (string) $target['orderId'], 'target_order' => $target]);
            $command = $record->placeCommand()->firstOrFail();
            $executed = $this->executed($target);
            if ($executed > 0) {
                $this->entitlements->consume($record->user_id, 'ctrader:copy:'.$record->ctrader_copy_id.':open');
                $record->copy()->update(['follower_position_id' => (string) $target['positionId'], 'follower_initial_volume' => $executed, 'follower_volume' => $executed]);
            }
            if ($this->status($target) !== 1 && $executed === 0) {
                $command->update(['status' => 'rejected', 'broker_order_id' => (string) $target['orderId'], 'error_code' => 'pending_terminal_unfilled', 'finished_at' => now()]);
                $this->entitlements->release($record->user_id, 'ctrader:copy:'.$record->ctrader_copy_id.':open');
            } elseif ($command->status !== 'filled') {
                $command->update(['status' => 'accepted', 'broker_order_id' => (string) $target['orderId'], 'broker_position_id' => $this->identifier($target['positionId'] ?? null),
                    'requested_volume' => (int) $target['tradeData']['volume'], 'error_code' => null]);
            }
        }, 3);
    }

    private function confirmOperation(CTraderConnection $connection, CTraderCommand $command, string $leaseOwner, bool $superseded = false): void
    {
        DB::transaction(function () use ($connection, $command, $leaseOwner, $superseded): void {
            $this->fence($connection, $leaseOwner);
            $command->update(['status' => $superseded ? 'superseded' : 'filled', 'error_code' => null, 'finished_at' => now(), 'confirmed_at_ms' => now()->getTimestampMs()]);
        }, 3);
    }

    private function finish(CTraderConnection $connection, CTraderPendingOrder $record, array $source, ?array $target, array $snapshots, string $leaseOwner): bool
    {
        return DB::transaction(function () use ($connection, $record, $source, $target, $snapshots, $leaseOwner): bool {
            $this->fence($connection, $leaseOwner);
            $record->refresh();
            $sourceExecuted = $this->executed($source);
            $targetExecuted = $target === null ? 0 : $this->executed($target);
            $sourceId = $this->identifier($source['positionId'] ?? null);
            $targetId = $target === null ? null : $this->identifier($target['positionId'] ?? null);
            $remote = $targetId === null ? null : ($snapshots[$record->follower_account_id][$targetId] ?? null);
            if (($sourceExecuted > 0 && $sourceId === null) || ($targetExecuted > 0 && ($targetId === null || $remote === null))
                || ($remote !== null && ((string) ($remote['tradeData']['symbolId'] ?? '') !== $record->copy->target_broker_symbol_id
                    || $this->side($remote) !== $record->copy->source_side || ($remote['tradeData']['label'] ?? null) !== 'dk-'.$record->placeCommand->command_id))) {
                $record->update(['status' => 'needs_review', 'last_error' => 'pending_position_snapshot_unverified']);

                return false;
            }
            $masterRef = $sourceExecuted > 0 ? $sourceId : 'cancelled-order-'.$record->source_order_id;
            if (CTraderCopy::where('copy_rule_id', $record->copy_rule_id)->where('master_position_id', $masterRef)->where('id', '!=', $record->ctrader_copy_id)->exists()
                || ($targetId !== null && CTraderCopy::whereIn('copy_rule_id', CopyRule::where('follower_account_id', $record->follower_account_id)->select('id'))
                    ->where('follower_position_id', $targetId)->where('id', '!=', $record->ctrader_copy_id)->exists())) {
                $record->update(['status' => 'needs_review', 'last_error' => 'pending_position_binding_conflict']);

                return false;
            }
            $copy = $record->copy()->firstOrFail();
            $command = $record->placeCommand()->firstOrFail();
            $attributes = ['master_position_id' => $masterRef, 'master_initial_volume' => max(1, (int) $source['tradeData']['volume']),
                'follower_position_id' => $targetId, 'follower_initial_volume' => $target === null ? 0 : (int) $target['tradeData']['volume'],
                'follower_volume' => $remote === null ? 0 : (int) $remote['tradeData']['volume'],
                'status' => $targetExecuted > 0 ? 'open' : ($sourceExecuted > 0 ? 'ignored' : 'closed')];
            if ($targetExecuted > 0) {
                $this->entitlements->consume($record->user_id, 'ctrader:copy:'.$copy->id.':open');
                $command->update(['status' => 'filled', 'broker_position_id' => $targetId, 'error_code' => null, 'finished_at' => now(), 'confirmed_at_ms' => now()->getTimestampMs()]);
            } else {
                $this->entitlements->release($record->user_id, 'ctrader:copy:'.$copy->id.':open');
                $command->update(['status' => 'rejected', 'error_code' => 'pending_terminal_unfilled', 'finished_at' => now()]);
            }
            $copy->update($attributes);
            $record->update(['status' => $sourceExecuted > 0 ? 'handed_off' : 'finished', 'source_order' => $source, 'last_error' => null]);
            AuditEntry::create(['user_id' => $record->user_id, 'action' => 'ctrader.pending_resolved', 'context' => ['copy_id' => $copy->id, 'source_filled' => $sourceExecuted > 0, 'target_filled' => $targetExecuted > 0]]);

            return true;
        }, 3);
    }

    private function sourceMatches(CTraderPendingOrder $record, array $order): bool
    {
        return $this->validOrder($order) && (string) $order['orderId'] === $record->source_order_id
            && (string) $order['tradeData']['symbolId'] === (string) $record->source_order['tradeData']['symbolId']
            && $this->side($order) === $this->side($record->source_order)
            && $order['orderType'] === $record->source_order['orderType'];
    }

    private function targetMatches(CTraderPendingOrder $record, array $order): bool
    {
        $copy = $record->copy;
        $command = $record->placeCommand;

        return $this->validOrder($order) && ($record->target_order_id === null || (string) $order['orderId'] === $record->target_order_id)
            && (string) $order['tradeData']['symbolId'] === $copy->target_broker_symbol_id && $this->side($order) === $copy->source_side
            && match ($order['orderType'] ?? null) {
                2, 'LIMIT' => 2, 3, 'STOP' => 3, default => null
            } === $command->payload['orderType']
            && ($order['clientOrderId'] ?? null) === $command->command_id && ($order['tradeData']['label'] ?? null) === 'dk-'.$command->command_id
            && ($record->target_order_id !== null || ($this->parametersMatch($command->payload, $order) && $this->sameTimeInForce($command->payload, $order)))
            && ($record->target_order === null || $this->executed($order) >= $this->executed($record->target_order));
    }

    private function validOrder(array $order): bool
    {
        $volume = $this->integer($order['tradeData']['volume'] ?? null);
        $executed = $this->executed($order);

        return $this->identifier($order['orderId'] ?? null) !== null && $this->identifier($order['tradeData']['symbolId'] ?? null) !== null
            && $volume !== null && $volume > 0 && $this->side($order) !== null && $this->status($order) !== null && $executed !== null && $executed <= $volume
            && ($this->status($order) !== 2 || $executed === $volume)
            && ($executed === 0 || $this->identifier($order['positionId'] ?? null) !== null);
    }

    private function parametersMatch(array $payload, array $order): bool
    {
        if (isset($payload['volume']) && $this->integer($order['tradeData']['volume'] ?? null) !== $payload['volume']) {
            return false;
        }
        foreach (['limitPrice', 'stopPrice', 'stopLoss', 'takeProfit', 'expirationTimestamp'] as $field) {
            if (array_key_exists($field, $payload)) {
                try {
                    if (! BigDecimal::of((string) $payload[$field])->isEqualTo((string) ($order[$field] ?? 0))) {
                        return false;
                    }
                } catch (Throwable) {
                    return false;
                }
            }
        }

        return true;
    }

    private function sameTimeInForce(array $payload, array $order): bool
    {
        $time = match ($order['timeInForce'] ?? null) {
            1, 'GOOD_TILL_DATE' => 1, 2, 'GOOD_TILL_CANCEL' => 2, default => null
        };

        return $time === $payload['timeInForce'];
    }

    private function enabled(User $owner, CopyRule $rule, TradingAccount $master, TradingAccount $follower): bool
    {
        return ! $owner->copy_paused && ! $owner->admin_copy_paused && $rule->enabled && $master->status === 'active' && $follower->status === 'active';
    }

    private function validSpecification(CTraderSymbol $symbol): bool
    {
        foreach (['lot_size', 'min_volume', 'max_volume', 'step_volume'] as $field) {
            $number = $this->integer($symbol->getAttributes()[$field] ?? null);
            if ($number === null || $number < 1) {
                return false;
            }
        }
        $digits = $this->integer($symbol->getAttributes()['digits'] ?? null);

        return $digits !== null && $digits <= 10 && $symbol->max_volume >= $symbol->min_volume;
    }

    private function scope(CTraderConnection $connection, ?TradingAccount $master, ?TradingAccount $follower): bool
    {
        return $master !== null && $follower !== null && $master->id !== $follower->id && $master->user_id === $connection->user_id && $follower->user_id === $connection->user_id
            && app(TradingEnvironment::class)->accountAllowed($master, $connection->environment ?? 'demo')
            && app(TradingEnvironment::class)->accountAllowed($follower, $connection->environment ?? 'demo')
            && $master->platform === 'ctrader' && $follower->platform === 'ctrader' && $master->account_type === 'HEDGED' && $follower->account_type === 'HEDGED'
            && $master->ctrader_connection_id === $connection->id && $follower->ctrader_connection_id === $connection->id;
    }

    private function fence(CTraderConnection $connection, string $leaseOwner): User
    {
        $owner = User::whereKey($connection->user_id)->lockForUpdate()->firstOrFail();
        $current = CTraderConnection::whereKey($connection->id)->lockForUpdate()->firstOrFail();
        if ($current->user_id !== $owner->id || $current->lease_owner !== $leaseOwner || ! $current->lease_expires_at?->isFuture() || $current->status === 'revoked'
            || ($current->environment ?? 'demo') !== ($connection->environment ?? 'demo') || ! app(TradingEnvironment::class)->enabled($current->environment ?? 'demo')) {
            throw new RuntimeException('ctrader_worker_lease_lost');
        }

        return $owner;
    }

    private function review(CTraderConnection $connection, CTraderPendingOrder $record, string $reason, string $leaseOwner): void
    {
        DB::transaction(function () use ($connection, $record, $reason, $leaseOwner): void {
            $this->fence($connection, $leaseOwner);
            $record->update(['status' => 'needs_review', 'last_error' => $reason]);
        }, 3);
    }

    private function identifier(mixed $value): ?string
    {
        $integer = $this->integer($value);

        return $integer !== null && $integer > 0 ? (string) $integer : null;
    }

    private function integer(mixed $value): ?int
    {
        if ((! is_int($value) && ! is_string($value)) || preg_match('/^(0|[1-9][0-9]{0,18})$/D', (string) $value) !== 1) {
            return null;
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return $integer === false ? null : $integer;
    }

    private function status(array $order): ?int
    {
        return match ($order['orderStatus'] ?? null) {
            1, 'ORDER_STATUS_ACCEPTED' => 1, 2, 'ORDER_STATUS_FILLED' => 2, 3, 'ORDER_STATUS_REJECTED' => 3,
            4, 'ORDER_STATUS_EXPIRED' => 4, 5, 'ORDER_STATUS_CANCELLED' => 5, default => null,
        };
    }

    private function executed(array $order): ?int
    {
        return $this->integer($order['executedVolume'] ?? ($this->status($order) === 2 ? ($order['tradeData']['volume'] ?? null) : 0));
    }

    private function side(array $order): ?int
    {
        return match ($order['tradeData']['tradeSide'] ?? null) {
            1, 'BUY' => 1, 2, 'SELL' => 2, default => null
        };
    }

    private function price(mixed $value, int $digits, bool $positive = false): ?float
    {
        if ((! is_int($value) && ! is_float($value) && ! is_string($value)) || (is_float($value) && ! is_finite($value))) {
            return null;
        }
        $price = BigDecimal::of((string) $value)->toScale($digits, RoundingMode::Unnecessary);

        return $price->isNegative() || ($positive && $price->isZero()) || $price->isGreaterThan('999999999999') ? null : (float) (string) $price;
    }
}
