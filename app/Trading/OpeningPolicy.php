<?php

namespace App\Trading;

use App\Models\CopyRule;

class OpeningPolicy
{
    public function valid(mixed $policy): bool
    {
        if ($policy === null) {
            return true;
        }
        if (! is_array($policy) || count($policy) !== 2 || ! array_key_exists('sides', $policy) || ! array_key_exists('windows', $policy)
            || ! is_array($policy['sides']) || ! array_is_list($policy['sides']) || count($policy['sides']) < 1 || count($policy['sides']) > 2) {
            return false;
        }
        foreach ($policy['sides'] as $side) {
            if (! in_array($side, ['buy', 'sell'], true)) {
                return false;
            }
        }
        if (count(array_unique($policy['sides'])) !== count($policy['sides'])) {
            return false;
        }
        if ($policy['windows'] === null) {
            return true;
        }
        if (! is_array($policy['windows']) || ! array_is_list($policy['windows']) || count($policy['windows']) < 1 || count($policy['windows']) > 28) {
            return false;
        }
        $intervals = [];
        foreach ($policy['windows'] as $window) {
            if (! is_array($window) || count($window) !== 3 || ! isset($window['day'], $window['start_minute'], $window['end_minute'])
                || ! is_int($window['day']) || $window['day'] < 1 || $window['day'] > 7
                || ! is_int($window['start_minute']) || $window['start_minute'] < 0 || $window['start_minute'] > 1439
                || ! is_int($window['end_minute']) || $window['end_minute'] < 1 || $window['end_minute'] > 1440
                || $window['start_minute'] >= $window['end_minute']) {
                return false;
            }
            foreach ($intervals[$window['day']] ?? [] as $interval) {
                if ($window['start_minute'] < $interval['end_minute'] && $window['end_minute'] > $interval['start_minute']) {
                    return false;
                }
            }
            $intervals[$window['day']][] = $window;
        }

        return true;
    }

    public function rejection(CopyRule $rule, string $side): ?string
    {
        $policy = $rule->opening_policy;
        if (! $this->valid($policy) || ($policy === null && ($rule->getAttributes()['opening_policy'] ?? null) !== null)) {
            return 'opening_policy_invalid';
        }
        if ($policy === null) {
            return null;
        }
        if (! in_array($side, $policy['sides'], true)) {
            return 'direction_filtered';
        }
        if ($policy['windows'] === null) {
            return null;
        }
        $instant = now()->toImmutable()->setTimezone('UTC');
        $minute = $instant->hour * 60 + $instant->minute;
        foreach ($policy['windows'] as $window) {
            if ($window['day'] === $instant->isoWeekday() && $minute >= $window['start_minute'] && $minute < $window['end_minute']) {
                return null;
            }
        }

        return 'outside_trading_schedule';
    }
}
