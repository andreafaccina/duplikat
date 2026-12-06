<?php

namespace Tests\Unit;

use App\Trading\OpeningPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OpeningPolicyValidationTest extends TestCase
{
    #[DataProvider('policyStructures')]
    public function test_policy_structure_ranges_and_intervals_follow_the_persisted_contract(mixed $policy, bool $valid): void
    {
        $this->assertSame($valid, (new OpeningPolicy)->valid($policy));
    }

    public static function policyStructures(): array
    {
        $window = ['day' => 1, 'start_minute' => 600, 'end_minute' => 660];
        $policy = ['sides' => ['buy', 'sell'], 'windows' => [$window]];
        $maximumWindows = [];
        foreach (range(1, 7) as $day) {
            foreach ([0, 60, 120, 180] as $start) {
                $maximumWindows[] = ['day' => $day, 'start_minute' => $start, 'end_minute' => $start + 60];
            }
        }

        return [
            'legacy_unrestricted' => [null, true],
            'canonical' => [$policy, true],
            'directions_only' => [['sides' => ['sell'], 'windows' => null], true],
            'unsorted_sides_and_windows' => [['windows' => [
                ['end_minute' => 1440, 'start_minute' => 1380, 'day' => 7], $window,
            ], 'sides' => ['sell', 'buy']], true],
            'both_without_schedule' => [['sides' => ['buy', 'sell'], 'windows' => null], true],
            'empty_sides' => [[...$policy, 'sides' => []], false],
            'duplicate_sides' => [[...$policy, 'sides' => ['buy', 'buy']], false],
            'unknown_side' => [[...$policy, 'sides' => ['BUY']], false],
            'too_many_sides' => [[...$policy, 'sides' => ['buy', 'sell', 'buy']], false],
            'sides_not_list' => [[...$policy, 'sides' => ['first' => 'buy']], false],
            'sides_not_array' => [[...$policy, 'sides' => 'buy'], false],
            'sides_null' => [[...$policy, 'sides' => null], false],
            'windows_empty' => [[...$policy, 'windows' => []], false],
            'windows_not_list' => [[...$policy, 'windows' => ['monday' => $window]], false],
            'windows_not_array' => [[...$policy, 'windows' => true], false],
            'max_windows' => [[...$policy, 'windows' => $maximumWindows], true],
            'too_many_windows' => [[...$policy, 'windows' => [...$maximumWindows, ['day' => 7, 'start_minute' => 240, 'end_minute' => 300]]], false],
            'day_zero' => [[...$policy, 'windows' => [[...$window, 'day' => 0]]], false],
            'day_eight' => [[...$policy, 'windows' => [[...$window, 'day' => 8]]], false],
            'day_string' => [[...$policy, 'windows' => [[...$window, 'day' => '1']]], false],
            'minute_boolean' => [[...$policy, 'windows' => [[...$window, 'start_minute' => true]]], false],
            'minute_fractional' => [[...$policy, 'windows' => [[...$window, 'start_minute' => 600.5]]], false],
            'minute_float_whole_number' => [[...$policy, 'windows' => [[...$window, 'end_minute' => 660.0]]], false],
            'midnight_end' => [[...$policy, 'windows' => [['day' => 7, 'start_minute' => 1439, 'end_minute' => 1440]]], true],
            'start_1440' => [[...$policy, 'windows' => [[...$window, 'start_minute' => 1440, 'end_minute' => 1440]]], false],
            'start_negative' => [[...$policy, 'windows' => [[...$window, 'start_minute' => -1]]], false],
            'end_zero' => [[...$policy, 'windows' => [[...$window, 'end_minute' => 0]]], false],
            'end_above_1440' => [[...$policy, 'windows' => [[...$window, 'end_minute' => 1441]]], false],
            'start_equals_end' => [[...$policy, 'windows' => [[...$window, 'end_minute' => 600]]], false],
            'start_after_end' => [[...$policy, 'windows' => [[...$window, 'end_minute' => 599]]], false],
            'overlapping_intervals' => [[...$policy, 'windows' => [$window, ['day' => 1, 'start_minute' => 650, 'end_minute' => 700]]], false],
            'adjacent_intervals' => [[...$policy, 'windows' => [$window, ['day' => 1, 'start_minute' => 660, 'end_minute' => 700]]], true],
            'same_intervals_different_days' => [[...$policy, 'windows' => [$window, [...$window, 'day' => 2]]], true],
            'window_missing_end' => [[...$policy, 'windows' => [['day' => 1, 'start_minute' => 600]]], false],
            'window_not_array' => [[...$policy, 'windows' => ['monday']], false],
            'extra_nested_key' => [[...$policy, 'windows' => [[...$window, 'timezone' => 'UTC']]], false],
            'extra_top_key' => [[...$policy, 'enabled' => false], false],
            'missing_windows' => [['sides' => ['buy']], false],
            'policy_not_array' => ['unrestricted', false],
        ];
    }
}
