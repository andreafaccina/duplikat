<?php

namespace App\Services\Security;

use InvalidArgumentException;

class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function secret(): string
    {
        $bytes = random_bytes(20);
        $buffer = 0;
        $bits = 0;
        $result = '';
        foreach (unpack('C*', $bytes) as $byte) {
            $buffer = ($buffer << 8) | $byte;
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $result .= self::ALPHABET[($buffer >> $bits) & 31];
            }
            $buffer &= (1 << $bits) - 1;
        }

        return $result;
    }

    public function code(#[\SensitiveParameter] string $secret, int $timestamp, int $digits = 6): string
    {
        if ($timestamp < 0 || ! in_array($digits, [6, 8], true)) {
            throw new InvalidArgumentException('Invalid TOTP timestamp or digit count.');
        }
        $counter = intdiv($timestamp, 30);
        $binaryCounter = pack('N2', intdiv($counter, 4294967296), $counter % 4294967296);
        $hash = hash_hmac('sha1', $binaryCounter, $this->decode($secret), true);
        $offset = ord($hash[19]) & 15;
        $value = unpack('N', substr($hash, $offset, 4))[1] & 2147483647;

        return str_pad((string) ($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    public function matchingStep(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, int $timestamp, ?int $lastStep = null): ?int
    {
        if ($timestamp < 0 || ! preg_match('/^[0-9]{6}$/D', $code)) {
            return null;
        }
        $step = intdiv($timestamp, 30);
        $matched = null;
        foreach ([$step - 1, $step, $step + 1] as $candidate) {
            if ($candidate >= 0 && hash_equals($this->code($secret, $candidate * 30), $code) && ($lastStep === null || $candidate > $lastStep)) {
                $matched = $candidate;
            }
        }

        return $matched;
    }

    public function uri(#[\SensitiveParameter] string $secret, string $email, string $issuer = 'Duplikat'): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer.':'.$email).'?'.http_build_query([
            'secret' => $secret, 'issuer' => $issuer, 'algorithm' => 'SHA1', 'digits' => 6, 'period' => 30,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    private function decode(#[\SensitiveParameter] string $secret): string
    {
        if (! preg_match('/^[A-Z2-7]{16,128}$/D', $secret)) {
            throw new InvalidArgumentException('Invalid TOTP secret.');
        }
        $buffer = 0;
        $bits = 0;
        $result = '';
        foreach (str_split($secret) as $character) {
            $buffer = ($buffer << 5) | strpos(self::ALPHABET, $character);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $result .= chr(($buffer >> $bits) & 255);
            }
            $buffer &= (1 << $bits) - 1;
        }

        return $result;
    }
}
