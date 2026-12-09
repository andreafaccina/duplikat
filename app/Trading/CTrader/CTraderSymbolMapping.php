<?php

namespace App\Trading\CTrader;

use App\Models\CopyRule;
use App\Models\CTraderCommand;
use App\Models\CTraderCopy;
use App\Models\CTraderSymbol;
use App\Trading\Terminal\TerminalSymbolMapping;

class CTraderSymbolMapping
{
    public function __construct(private TerminalSymbolMapping $names) {}

    /** @return array{master: string, follower: string} */
    public function pair(CopyRule $rule, string $canonical): array
    {
        return $this->names->pair($rule, $canonical);
    }

    /** @return array{canonical: string, master: string, follower: string}|null */
    public function forSource(CopyRule $rule, string $rawSource): ?array
    {
        return $this->names->forSource($rule, $rawSource);
    }

    public function compatible(CTraderSymbol $source, CTraderSymbol $target, string $canonical): bool
    {
        if (! $this->names->validName($source->name, $canonical) || ! $this->names->validName($target->name, $canonical)
            || ! $this->fresh($source) || ! $this->fresh($target) || $source->lot_size < 1 || $target->lot_size < 1) {
            return false;
        }
        $alias = $source->name !== $canonical || $target->name !== $canonical;
        if (! $this->names->sameInstrument($source->getAttributes(), $target->getAttributes(), $canonical)) {
            return false;
        }
        $generic = ! in_array($canonical, ['EURUSD', 'GBPUSD'], true);
        if (($alias || $generic) && ($source->digits === null || $target->digits === null || $source->digits !== $target->digits
            || $source->digits < 0 || $source->digits > 10 || $source->lot_size !== $target->lot_size)) {
            return false;
        }

        return true;
    }

    public function canonical(CTraderSymbol $symbol): ?string
    {
        return $this->names->canonical($symbol->getAttributes());
    }

    public function target(CTraderCopy $copy): string
    {
        return $copy->target_symbol ?? $copy->symbol;
    }

    public function targetId(CTraderCopy $copy): ?string
    {
        $value = $copy->target_broker_symbol_id ?? $this->openPayload($copy)['symbolId'] ?? null;

        return $this->symbolId($value);
    }

    public function side(CTraderCopy $copy): ?int
    {
        $value = $copy->source_side ?? $this->openPayload($copy)['tradeSide'] ?? null;

        return match ($value) {
            1, '1', 'BUY' => 1, 2, '2', 'SELL' => 2, default => null
        };
    }

    public function locked(CopyRule $rule): bool
    {
        return CTraderCopy::where('copy_rule_id', $rule->id)->whereNotIn('status', ['closed', 'externally_closed', 'ignored', 'rejected'])->exists()
            || CTraderCommand::whereHas('copy', fn ($query) => $query->where('copy_rule_id', $rule->id))
                ->whereIn('status', ['prepared', 'submitting', 'submitted', 'accepted', 'partially_filled', 'unknown', 'retry_requested'])->exists();
    }

    private function fresh(CTraderSymbol $symbol): bool
    {
        return $symbol->enabled && $symbol->details_at !== null && $symbol->details_at->lte(now())
            && $symbol->details_at->gte(now()->subSeconds((int) config('ctrader.symbol_max_age_seconds', 86400)));
    }

    /** @return array<string, mixed> */
    private function openPayload(CTraderCopy $copy): array
    {
        return CTraderCommand::where('ctrader_copy_id', $copy->id)->where('kind', 'open')->orderBy('id')->first(['payload'])?->payload ?? [];
    }

    private function symbolId(mixed $value): ?string
    {
        if ((! is_string($value) && ! is_int($value)) || ! preg_match('/^[1-9][0-9]{0,18}$/D', (string) $value)
            || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            return null;
        }

        return (string) $value;
    }
}
