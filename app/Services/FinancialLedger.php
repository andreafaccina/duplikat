<?php

namespace App\Services;

use App\Models\TradingAccount;
use App\Models\User;
use App\Trading\EconomicSnapshot;
use App\Trading\TradingEnvironment;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class FinancialLedger
{
    public const SOURCES = ['mt4', 'mt5', 'ctrader'];

    public const MONEY = ['gross_profit', 'commission', 'swap', 'fee', 'cashflow'];

    /** Broker adapters only; browser requests cannot write this ledger. */
    public function ingest(TradingAccount $account, string $source, array $deals): array
    {
        $this->account($account, $source);
        if (count($deals) > 200 || ! array_is_list($deals)) {
            throw new InvalidArgumentException('Financial batch exceeds its bounds.');
        }
        $rows = array_map(fn (array $deal): array => $this->normalize($account, $source, $deal), $deals);

        return DB::transaction(function () use ($account, $source, $rows): array {
            $this->lockAccount($account, $source);
            $attributions = $this->attributions($account, $source, $rows);
            $result = ['inserted' => 0, 'replayed' => 0, 'revised' => 0, 'conflicts' => 0];
            foreach ($rows as $row) {
                $hash = hash('sha256', json_encode(array_diff_key($row, ['source_revision' => true]), JSON_THROW_ON_ERROR));
                $existing = DB::table('financial_deals')->where('trading_account_id', $account->id)->where('source', $source)->where('external_id', $row['external_id'])->lockForUpdate()->first();
                if ($existing === null) {
                    DB::table('financial_deals')->insert([...$row, 'user_id' => $account->user_id, 'trading_account_id' => $account->id,
                        'copy_rule_id' => $attributions[$row['position_ref'].'|'.$row['symbol']] ?? null, 'content_hash' => $hash,
                        'conflicted' => false, 'created_at' => now(), 'updated_at' => now()]);
                    $result['inserted']++;

                    continue;
                }
                if ((int) $existing->user_id !== $account->user_id) {
                    throw new InvalidArgumentException('Financial ownership mismatch.');
                }
                $newer = $row['source_revision'] !== null && ($existing->source_revision === null || $row['source_revision'] > (int) $existing->source_revision);
                if (hash_equals($existing->content_hash, $hash)) {
                    if ($newer) {
                        DB::table('financial_deals')->where('id', $existing->id)->update(['source_revision' => $row['source_revision'], 'conflicted' => false, 'updated_at' => now()]);
                    }
                    $result['replayed']++;

                    continue;
                }
                $identity = ['kind', 'basis', 'occurred_at_ms', 'position_ref', 'order_ref', 'symbol', 'side', 'currency', 'volume_unit'];
                $sameIdentity = true;
                foreach ($identity as $field) {
                    if ((string) $existing->{$field} !== (string) $row[$field]) {
                        $sameIdentity = false;
                    }
                }
                if ($sameIdentity && $row['source_revision'] !== null && $existing->source_revision !== null
                    && $row['source_revision'] < (int) $existing->source_revision) {
                    $result['replayed']++;

                    continue;
                }
                if ($newer && $sameIdentity) {
                    DB::table('financial_deal_revisions')->insertOrIgnore(['financial_deal_id' => $existing->id,
                        'content_hash' => $existing->content_hash, 'previous_data' => json_encode((array) $existing, JSON_THROW_ON_ERROR), 'recorded_at' => now()]);
                    DB::table('financial_deals')->where('id', $existing->id)->update([...$row, 'content_hash' => $hash, 'conflicted' => false, 'updated_at' => now()]);
                    $result['revised']++;
                } elseif (DB::table('financial_deal_revisions')->where('financial_deal_id', $existing->id)->where('content_hash', $hash)->exists()) {
                    $result['replayed']++;
                } else {
                    DB::table('financial_deals')->where('id', $existing->id)->update(['conflicted' => true, 'updated_at' => now()]);
                    $result['conflicts']++;
                }
            }

            return $result;
        }, 3);
    }

    public function coverage(TradingAccount $account, string $source, string $from, string $to, bool $complete, string $reason, ?array $snapshot = null): void
    {
        $this->account($account, $source);
        if ($snapshot === null && app(EconomicSnapshot::class)->valid($account, $account->economic_snapshot)) {
            $snapshot = $account->economic_snapshot;
        }
        $fromMs = self::timestamp($from);
        $toMs = self::timestamp($to);
        if ($toMs < $fromMs || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $reason) !== 1) {
            throw new InvalidArgumentException('Invalid financial coverage.');
        }
        $equity = null;
        if ($snapshot !== null) {
            if (($snapshot['currency'] ?? null) !== $account->currency) {
                throw new InvalidArgumentException('Financial snapshot currency mismatch.');
            }
            $equity = ['user_id' => $account->user_id, 'trading_account_id' => $account->id, 'source' => $source,
                'currency' => $account->currency, 'observed_at_ms' => self::timestamp($snapshot['observed_at'] ?? null), 'created_at' => now()];
            foreach (['balance', 'equity', 'unrealized_pnl'] as $field) {
                $equity[$field] = self::decimal($snapshot[$field] ?? null);
            }
        }
        DB::transaction(function () use ($account, $source, $fromMs, $toMs, $complete, $reason, $equity): void {
            $this->lockAccount($account, $source);
            $version = (int) DB::table('financial_sync_windows')->where('trading_account_id', $account->id)->where('source', $source)->max('evidence_version');
            if ($version === PHP_INT_MAX) {
                throw new InvalidArgumentException('Financial evidence version exhausted.');
            }
            $this->replaceCoverage($account, $source, ['user_id' => $account->user_id, 'trading_account_id' => $account->id,
                'source' => $source, 'from_ms' => $fromMs, 'to_ms' => $toMs, 'complete' => $complete, 'reason' => $reason,
                'evidence_version' => $version + 1, 'created_at' => now()->toDateTimeString(), 'updated_at' => now()->toDateTimeString()]);
            if ($equity !== null) {
                DB::table('financial_equity_snapshots')->insertOrIgnore($equity);
            }
        }, 3);
    }

    public static function decimal(mixed $value, int $scale = 8, bool $signed = true): string
    {
        if (! is_string($value) || preg_match('/^'.($signed ? '-?' : '').'[0-9]{1,18}(?:\.[0-9]{1,'.$scale.'})?$/D', $value) !== 1) {
            throw new InvalidArgumentException('Invalid exact financial decimal.');
        }

        return (string) BigDecimal::of($value)->toScale($scale);
    }

    public static function timestamp(mixed $value): int
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|\+00:00)$/D', $value) !== 1) {
            throw new InvalidArgumentException('Invalid UTC financial timestamp.');
        }
        $date = CarbonImmutable::parse($value, 'UTC');
        if ($date->format('Y-m-d\TH:i:s') !== substr($value, 0, 19) || $date->getTimestampMs() < 0 || $date->gt(now()->addMinutes(5))) {
            throw new InvalidArgumentException('Invalid UTC financial timestamp.');
        }

        return $date->getTimestamp() * 1000 + intdiv((int) $date->format('u'), 1000);
    }

    private function normalize(TradingAccount $account, string $source, array $deal): array
    {
        if (($deal['currency'] ?? null) !== $account->currency || ! in_array($deal['kind'] ?? null, ['open', 'close', 'cashflow', 'adjustment'], true)
            || ($deal['basis'] ?? null) !== ($source === 'mt4' ? 'closed_trade' : 'deal_cashflow') || ! is_bool($deal['costs_complete'] ?? null)) {
            throw new InvalidArgumentException('Invalid financial provenance.');
        }
        $row = ['source' => $source, 'external_id' => $this->reference($deal['external_id'] ?? null, false),
            'occurred_at_ms' => self::timestamp($deal['occurred_at'] ?? null), 'source_revision' => $deal['source_revision'] ?? null,
            'kind' => $deal['kind'], 'basis' => $deal['basis'], 'position_ref' => $this->reference($deal['position_ref'] ?? null),
            'order_ref' => $this->reference($deal['order_ref'] ?? null), 'symbol' => $deal['symbol'] ?? null, 'side' => $deal['side'] ?? null,
            'volume' => isset($deal['volume']) ? self::decimal($deal['volume'], signed: false) : null,
            'volume_unit' => $deal['volume_unit'] ?? null, 'price' => isset($deal['price']) ? self::decimal($deal['price'], 10, false) : null,
            'currency' => $account->currency, 'costs_complete' => $deal['costs_complete']];
        if ($row['source_revision'] !== null) {
            if ((! is_int($row['source_revision']) && ! is_string($row['source_revision'])) || preg_match('/^[0-9]{1,16}$/D', (string) $row['source_revision']) !== 1
                || (int) $row['source_revision'] > now()->addMinutes(5)->getTimestampMs()) {
                throw new InvalidArgumentException('Invalid broker financial revision.');
            }
            $row['source_revision'] = (int) $row['source_revision'];
        }
        if (($row['symbol'] !== null && (! is_string($row['symbol']) || preg_match('/^[A-Za-z0-9_.#-]{1,40}$/D', $row['symbol']) !== 1))
            || ! in_array($row['side'], [null, 'buy', 'sell'], true) || ! in_array($row['volume_unit'], [null, 'lots', 'broker_units'], true)
            || (($row['volume'] === null) !== ($row['volume_unit'] === null))) {
            throw new InvalidArgumentException('Invalid financial instrument metadata.');
        }
        foreach (self::MONEY as $field) {
            $row[$field] = self::decimal($deal[$field] ?? null);
        }
        if ($row['kind'] !== 'cashflow' && ! BigDecimal::of($row['cashflow'])->isZero()) {
            throw new InvalidArgumentException('Cash movement must remain separate from trading results.');
        }
        if ($row['kind'] === 'cashflow' && array_any(['gross_profit', 'commission', 'swap', 'fee'], fn (string $field): bool => ! BigDecimal::of($row[$field])->isZero())) {
            throw new InvalidArgumentException('Cash movement cannot count as trading profit.');
        }

        return $row;
    }

    private function reference(mixed $value, bool $nullable = true): ?string
    {
        if ($value === null && $nullable) {
            return null;
        }
        if (! is_string($value) || preg_match('/^[A-Za-z0-9_.:#-]{1,100}$/D', $value) !== 1) {
            throw new InvalidArgumentException('Invalid financial broker reference.');
        }

        return $value;
    }

    /** Coverage is a compact current projection; financial deals and revision evidence are never deleted here. */
    private function replaceCoverage(TradingAccount $account, string $source, array $incoming): void
    {
        $query = DB::table('financial_sync_windows')->where('trading_account_id', $account->id)->where('source', $source);
        $existing = (clone $query)->orderBy('from_ms')->limit(5001)->get();
        if ($existing->count() > 5000) {
            throw new InvalidArgumentException('Financial coverage projection exceeds its bounds.');
        }
        $pieces = [$incoming];
        foreach ($existing as $window) {
            $row = (array) $window;
            unset($row['id']);
            $start = (int) $row['from_ms'];
            $end = (int) $row['to_ms'];
            if ($end < $incoming['from_ms'] || $start > $incoming['to_ms']) {
                $pieces[] = $row;

                continue;
            }
            if ($start < $incoming['from_ms']) {
                $pieces[] = [...$row, 'to_ms' => $incoming['from_ms'] - 1];
            }
            if ($end > $incoming['to_ms']) {
                $pieces[] = [...$row, 'from_ms' => $incoming['to_ms'] + 1];
            }
        }
        usort($pieces, fn (array $a, array $b): int => (int) $a['from_ms'] <=> (int) $b['from_ms']);
        $merged = [];
        foreach ($pieces as $piece) {
            $last = count($merged) - 1;
            if ($last >= 0 && (int) $piece['from_ms'] === (int) $merged[$last]['to_ms'] + 1
                && (bool) $piece['complete'] === (bool) $merged[$last]['complete']
                && ($piece['reason'] === $merged[$last]['reason'] || (bool) $piece['complete'])) {
                $merged[$last]['to_ms'] = $piece['to_ms'];
                $merged[$last]['evidence_version'] = max((int) $merged[$last]['evidence_version'], (int) $piece['evidence_version']);
                $merged[$last]['updated_at'] = min($merged[$last]['updated_at'], $piece['updated_at']);
                if ($merged[$last]['reason'] !== $piece['reason']) {
                    $merged[$last]['reason'] = 'complete';
                }
            } else {
                $merged[] = $piece;
            }
        }
        $query->delete();
        foreach (array_chunk($merged, 500) as $chunk) {
            DB::table('financial_sync_windows')->insert($chunk);
        }
    }

    private function account(TradingAccount $account, string $source): void
    {
        if (! in_array($source, self::SOURCES, true) || $account->platform !== $source
            || ! app(TradingEnvironment::class)->accountAllowed($account)
            || ! in_array($account->mode, $source === 'ctrader' ? ['ctrader_demo', 'ctrader_live'] : ['terminal_demo', 'terminal_live'], true)) {
            throw new InvalidArgumentException('Financial history requires a verified broker account.');
        }
    }

    private function lockAccount(TradingAccount $account, string $source): void
    {
        User::whereKey($account->user_id)->lockForUpdate()->firstOrFail();
        $current = TradingAccount::where('user_id', $account->user_id)->findOrFail($account->id);
        $this->account($current, $source);
        if ($current->currency !== $account->currency) {
            throw new InvalidArgumentException('Financial currency changed during ingestion.');
        }
    }

    /** Position identity is persisted by the copier; names, magic and agent-supplied rule IDs are insufficient. */
    private function attributions(TradingAccount $account, string $source, array $rows): array
    {
        if ($account->account_type === 'NETTED') {
            return [];
        }
        $refs = array_values(array_unique(array_filter(array_column($rows, 'position_ref'))));
        if ($refs === []) {
            return [];
        }
        $table = $source === 'ctrader' ? 'ctrader_copies' : 'terminal_copies';
        $field = $source === 'ctrader' ? 'follower_position_id' : 'follower_position_ref';
        $copies = DB::table($table.' as copy')->join('copy_rules as rule', 'rule.id', '=', 'copy.copy_rule_id')
            ->join('trading_accounts as master', 'master.id', '=', 'rule.master_account_id')
            ->where('copy.user_id', $account->user_id)->where('rule.user_id', $account->user_id)->where('master.user_id', $account->user_id)
            ->where('rule.follower_account_id', $account->id)->whereIn('copy.'.$field, $refs)
            ->get(['copy.copy_rule_id', 'copy.'.$field.' as position_ref', 'copy.symbol', 'copy.target_symbol']);
        $matches = [];
        foreach ($copies as $copy) {
            $key = $copy->position_ref.'|'.($copy->target_symbol ?? $copy->symbol);
            $matches[$key][(int) $copy->copy_rule_id] = true;
        }

        return array_map(fn (array $rules): ?int => count($rules) === 1 ? (int) array_key_first($rules) : null, $matches);
    }
}
