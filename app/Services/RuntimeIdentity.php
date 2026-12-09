<?php

namespace App\Services;

use InvalidArgumentException;

class RuntimeIdentity
{
    public static function name(string $suffix): string
    {
        $node = config('operations.instance_id') ?: gethostname();
        if (! is_string($node) || preg_match('/^[A-Za-z0-9_.-]{1,70}$/D', $node) !== 1
            || preg_match('/^[A-Za-z0-9_-]{1,28}$/D', $suffix) !== 1) {
            throw new InvalidArgumentException('Invalid runtime instance identity.');
        }

        return $node.':'.$suffix;
    }
}
