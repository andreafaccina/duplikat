<?php

namespace App\Trading\Terminal;

use App\Models\CopyRule;
use App\Models\TerminalCommand;
use App\Models\TerminalCopy;
use Brick\Math\BigDecimal;
use Throwable;

class TerminalSymbolMapping
{
    /** @return array{master: string, follower: string} */
    public function pair(CopyRule $rule, string $canonical): array
    {
        $mapping = $rule->symbol_mappings[$canonical] ?? null;
        if ($mapping === null) {
            return ['master' => $canonical, 'follower' => $canonical];
        }

        return is_array($mapping) ? ['master' => $mapping['master'] ?? '', 'follower' => $mapping['follower'] ?? ''] : ['master' => '', 'follower' => ''];
    }

    /** @return array{canonical: string, master: string, follower: string}|null */
    public function forSource(CopyRule $rule, string $rawSource): ?array
    {
        foreach ($rule->symbols as $canonical) {
            $pair = $this->pair($rule, $canonical);
            if ($pair['master'] === $rawSource && $this->validName($pair['master'], $canonical) && $this->validName($pair['follower'], $canonical)) {
                return ['canonical' => $canonical, ...$pair];
            }
        }

        return null;
    }

    public function validName(string $name, string $canonical): bool
    {
        return in_array($canonical, ['EURUSD', 'GBPUSD'], true) && preg_match('/^'.$canonical.'[A-Za-z0-9_.#-]{0,34}$/D', $name) === 1;
    }

    public function target(TerminalCopy $copy): string
    {
        return $copy->target_symbol ?? $copy->symbol;
    }

    public function compatible(array $sourceSpec, array $targetSpec, string $canonical, string $source, string $target): bool
    {
        if (! $this->validName($source, $canonical) || ! $this->validName($target, $canonical)
            || ($sourceSpec['name'] ?? null) !== $source || ($targetSpec['name'] ?? null) !== $target
            || ! isset($sourceSpec['digits'], $targetSpec['digits'], $sourceSpec['contract_size'], $targetSpec['contract_size'])
            || (int) $sourceSpec['digits'] !== (int) $targetSpec['digits']) {
            return false;
        }
        try {
            if (! BigDecimal::of($sourceSpec['contract_size'])->isPositive() || ! BigDecimal::of($sourceSpec['contract_size'])->isEqualTo($targetSpec['contract_size'])) {
                return false;
            }
        } catch (Throwable) {
            return false;
        }
        foreach ([$sourceSpec, $targetSpec] as $spec) {
            if ($source !== $canonical || $target !== $canonical || ($spec['base_currency'] ?? null) !== null || ($spec['quote_currency'] ?? null) !== null) {
                if (($spec['base_currency'] ?? null) !== substr($canonical, 0, 3) || ($spec['quote_currency'] ?? null) !== substr($canonical, 3, 3)) {
                    return false;
                }
            }
        }

        return true;
    }

    public function locked(CopyRule $rule): bool
    {
        return TerminalCopy::where('copy_rule_id', $rule->id)->whereNotIn('status', ['closed', 'externally_closed', 'ignored', 'rejected'])->exists()
            || TerminalCommand::whereHas('copy', fn ($query) => $query->where('copy_rule_id', $rule->id))
                ->whereIn('status', ['queued', 'dispatched', 'unknown', 'retry_requested'])->exists();
    }
}
