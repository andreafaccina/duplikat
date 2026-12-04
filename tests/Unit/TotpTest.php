<?php

namespace Tests\Unit;

use App\Services\Security\Totp;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class TotpTest extends TestCase
{
    public function test_sha1_totp_matches_all_rfc_6238_vectors_including_timestamps_after_2038(): void
    {
        $totp = new Totp;
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        foreach ([59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924',
            2000000000 => '69279037', 20000000000 => '65353130'] as $timestamp => $expected) {
            $this->assertSame($expected, $totp->code($secret, $timestamp, 8));
        }
    }

    public function test_verification_accepts_only_the_clock_window_and_a_new_counter(): void
    {
        $totp = new Totp;
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $time = 1234567890;
        $step = intdiv($time, 30);
        $this->assertSame($step, $totp->matchingStep($secret, $totp->code($secret, $time), $time));
        $this->assertSame($step - 1, $totp->matchingStep($secret, $totp->code($secret, $time - 30), $time));
        $this->assertSame($step + 1, $totp->matchingStep($secret, $totp->code($secret, $time + 30), $time));
        $this->assertNull($totp->matchingStep($secret, $totp->code($secret, $time - 60), $time));
        $this->assertNull($totp->matchingStep($secret, $totp->code($secret, $time), $time, $step));
        $this->assertNull($totp->matchingStep($secret, '12345', $time));
        $this->assertNull($totp->matchingStep($secret, '12x456', $time));
    }

    public function test_secret_and_uri_are_compatible_with_manual_authenticator_configuration(): void
    {
        $totp = new Totp;
        $secret = $totp->secret();
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/D', $secret);
        $this->assertNotSame($secret, $totp->secret());
        $uri = $totp->uri($secret, 'andrea+test@example.com');
        $this->assertStringStartsWith('otpauth://totp/Duplikat%3Aandrea%2Btest%40example.com?', $uri);
        $this->assertStringContainsString('secret='.$secret.'&issuer=Duplikat&algorithm=SHA1&digits=6&period=30', $uri);
    }

    public function test_malformed_secret_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Totp)->code('INVALID_SECRET!', 1234567890);
    }

    public function test_counter_above_unsigned_32_bit_range_is_encoded_without_truncation(): void
    {
        $this->assertSame('108930', (new Totp)->code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 4294967297 * 30));
    }
}
