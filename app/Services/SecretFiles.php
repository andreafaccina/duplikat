<?php

namespace App\Services;

use RuntimeException;

class SecretFiles
{
    /** Called only by configuration files; cached configuration never rereads secret files. */
    public static function value(#[\SensitiveParameter] mixed $value, mixed $path, string $name, bool $allowEmpty = false): mixed
    {
        if ($path === null || $path === '') {
            return $value;
        }
        if (! is_string($path) || ! is_file($path) || ! is_readable($path) || ($value !== null && $value !== '')) {
            throw new RuntimeException('Secret source unavailable or ambiguous: '.$name.'.');
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Secret source unavailable: '.$name.'.');
        }
        try {
            $contents = stream_get_contents($handle, 65537);
        } finally {
            fclose($handle);
        }
        if (! is_string($contents) || strlen($contents) > 65536) {
            throw new RuntimeException('Invalid secret file: '.$name.'.');
        }
        $contents = rtrim($contents, "\r\n");
        if ((! $allowEmpty && $contents === '') || strpbrk($contents, "\r\n\0") !== false) {
            throw new RuntimeException('Invalid secret file: '.$name.'.');
        }

        return $contents;
    }
}
