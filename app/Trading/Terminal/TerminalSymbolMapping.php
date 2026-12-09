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
        if (! $this->validIdentifier($canonical) || ! $this->validIdentifier($name)) {
            return false;
        }

        return ! in_array($canonical, ['EURUSD', 'GBPUSD'], true) || str_starts_with($name, $canonical);
    }

    public function validIdentifier(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_.#-]{1,40}$/D', $value) === 1;
    }

    public function canonical(array $spec): ?string
    {
        $pair = $this->assetPair($spec);
        if ($pair !== null) {
            return $pair[0].$pair[1];
        }
        $name = $spec['name'] ?? null;
        if (! $this->validIdentifier($name)) {
            return null;
        }
        if (in_array($name, ['EURUSD', 'GBPUSD'], true) || $this->validIsin($spec['isin'] ?? null)) {
            return $name;
        }

        return null;
    }

    /** Broker-provided identifiers are compared exactly; display names never prove a non-FX instrument. */
    public function sameInstrument(array $source, array $target, string $canonical): bool
    {
        if (($source['expiration_at'] ?? null) !== ($target['expiration_at'] ?? null)) {
            return false;
        }
        $sourceIsin = $source['isin'] ?? null;
        $targetIsin = $target['isin'] ?? null;
        if ($sourceIsin !== null || $targetIsin !== null) {
            return $this->validIsin($sourceIsin) && $sourceIsin === $targetIsin
                && ($source['base_currency'] ?? null) === ($target['base_currency'] ?? null)
                && ($source['quote_currency'] ?? null) === ($target['quote_currency'] ?? null);
        }
        if (in_array($canonical, ['EURUSD', 'GBPUSD'], true) && ($source['name'] ?? null) === $canonical && ($target['name'] ?? null) === $canonical) {
            foreach ([$source, $target] as $spec) {
                if ((($spec['base_currency'] ?? null) !== null || ($spec['quote_currency'] ?? null) !== null)
                    && (($spec['base_currency'] ?? null) !== substr($canonical, 0, 3) || ($spec['quote_currency'] ?? null) !== substr($canonical, 3, 3))) {
                    return false;
                }
            }

            return true;
        }
        $sourcePair = $this->assetPair($source);
        $targetPair = $this->assetPair($target);
        if ($sourcePair !== null || $targetPair !== null) {
            return $sourcePair !== null && $sourcePair === $targetPair && $canonical === $sourcePair[0].$sourcePair[1];
        }

        return false;
    }

    /** @return array{string, string}|null */
    private function assetPair(array $spec): ?array
    {
        $base = $spec['base_currency'] ?? null;
        $quote = $spec['quote_currency'] ?? null;

        return is_string($base) && is_string($quote) && $base !== $quote
            && preg_match('/^[A-Z][A-Z0-9]{0,15}$/D', $base) === 1 && preg_match('/^[A-Z][A-Z0-9]{0,15}$/D', $quote) === 1 ? [$base, $quote] : null;
    }

    private function validIsin(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Z]{2}[A-Z0-9]{9}[0-9]$/D', $value) === 1;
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

        return $this->sameInstrument($sourceSpec, $targetSpec, $canonical);
    }

    public function locked(CopyRule $rule): bool
    {
        return TerminalCopy::where('copy_rule_id', $rule->id)->whereNotIn('status', ['closed', 'externally_closed', 'ignored', 'rejected'])->exists()
            || TerminalCommand::whereHas('copy', fn ($query) => $query->where('copy_rule_id', $rule->id))
                ->whereIn('status', ['queued', 'dispatched', 'unknown', 'retry_requested'])->exists();
    }
}
