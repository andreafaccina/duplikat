<?php

namespace Tests\Unit;

use App\Services\SecretFiles;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SecretFilesTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            unlink($file);
        }
        parent::tearDown();
    }

    private function file(string $contents): string
    {
        $file = tempnam(sys_get_temp_dir(), 'duplikat-secret-test-');
        file_put_contents($file, $contents);
        $this->files[] = $file;

        return $file;
    }

    public function test_direct_configuration_remains_compatible_when_no_file_is_requested(): void
    {
        $this->assertSame('fake-value', SecretFiles::value('fake-value', null, 'APP_KEY'));
        $this->assertNull(SecretFiles::value(null, '', 'MAIL_PASSWORD'));
    }

    public function test_file_configuration_strips_line_endings_without_changing_the_secret(): void
    {
        $this->assertSame(' fake-value ', SecretFiles::value('', $this->file(" fake-value \r\n"), 'APP_KEY'));
        $this->assertSame('', SecretFiles::value('', $this->file(''), 'PAYPAL_SECRET', allowEmpty: true));
    }

    public function test_ambiguous_sources_fail_without_disclosing_the_secret_or_path(): void
    {
        $file = $this->file('private-file-marker');
        try {
            SecretFiles::value('private-env-marker', $file, 'APP_KEY');
            $this->fail('Ambiguous secrets must fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString($file, $exception->getMessage());
            $this->assertStringNotContainsString('private-env-marker', $exception->getMessage());
            $this->assertStringNotContainsString('private-file-marker', $exception->getMessage());
        }
    }

    public function test_missing_declared_file_never_falls_back_to_an_empty_or_old_value(): void
    {
        $this->expectException(RuntimeException::class);
        SecretFiles::value('', __DIR__.'/absent-secret-file', 'DB_PASSWORD');
    }

    public function test_multiline_null_empty_and_oversized_secrets_are_rejected(): void
    {
        foreach (["one\ntwo", "one\0two", '', str_repeat('a', 65537)] as $contents) {
            try {
                SecretFiles::value('', $this->file($contents), 'APP_KEY');
                $this->fail('Invalid secret files must fail.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Invalid secret file: APP_KEY.', $exception->getMessage());
            }
        }
    }
}
