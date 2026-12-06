<?php

namespace Tests\Unit;

use App\Models\TradingAccount;
use App\Trading\PositionLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PositionLimitConfigurationTest extends TestCase
{
    #[DataProvider('configurations')]
    public function test_position_limits_are_nullable_bounded_integers_and_unrestricted_or_invalid_limits_do_not_count(mixed $raw, ?string $expected, bool $counts): void
    {
        $account = new TradingAccount;
        $account->setRawAttributes(['max_open_positions' => $raw]);
        $calls = 0;

        $reason = (new PositionLimit)->rejection($account, function (int $maximum) use (&$calls): int {
            $calls++;

            return $maximum;
        });

        $this->assertSame($expected, $reason);
        $this->assertSame($counts ? 1 : 0, $calls);
    }

    public static function configurations(): array
    {
        $invalid = 'invalid_position_limit_configuration';

        return ['legacy' => [null, null, false], 'minimum' => [1, 'max_open_positions_exceeded', true],
            'maximum' => [200, 'max_open_positions_exceeded', true], 'PDO string' => ['200', 'max_open_positions_exceeded', true],
            'zero' => [0, $invalid, false], 'negative' => [-1, $invalid, false], 'overflow' => [201, $invalid, false],
            'boolean' => [true, $invalid, false], 'fraction' => [1.5, $invalid, false], 'float integer' => [1.0, $invalid, false],
            'empty' => ['', $invalid, false], 'noncanonical' => ['01', $invalid, false], 'decimal' => ['1.0', $invalid, false],
            'scientific' => ['1e2', $invalid, false], 'array' => [[1], $invalid, false], 'oversized string' => ['999999999999999999999999', $invalid, false]];
    }
}
