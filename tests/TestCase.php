<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** Object member order may change in MySQL JSON; list order and scalar types remain strict. */
    protected function assertSameJsonObject(array $expected, array $actual): void
    {
        $this->assertSame($this->canonicalJsonMembers($expected), $this->canonicalJsonMembers($actual));
    }

    private function canonicalJsonMembers(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $member) {
            if (is_array($member)) {
                $value[$key] = $this->canonicalJsonMembers($member);
            }
        }

        return $value;
    }
}
