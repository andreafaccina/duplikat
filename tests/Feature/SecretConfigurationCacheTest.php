<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class SecretConfigurationCacheTest extends TestCase
{
    public function test_file_secrets_are_resolved_during_cache_build_and_rotated_only_on_rebuild(): void
    {
        $relativeDirectory = '.codex/secret-cache-test-'.bin2hex(random_bytes(8));
        $directory = base_path($relativeDirectory);
        mkdir($directory, 0700, true);
        $source = $directory.DIRECTORY_SEPARATOR.'app-key';
        $cache = $directory.DIRECTORY_SEPARATOR.'config.php';
        $first = 'base64:'.base64_encode(random_bytes(32));
        $second = 'base64:'.base64_encode(random_bytes(32));
        file_put_contents($source, $first."\n");
        // An actual empty process variable is removed by Windows; Laravel's literal preserves the override.
        $environment = ['APP_ENV' => 'testing', 'APP_KEY' => '(empty)', 'APP_KEY_FILE' => $source,
            'APP_CONFIG_CACHE' => $relativeDirectory.'/config.php', 'DB_PASSWORD' => '(empty)', 'DB_PASSWORD_FILE' => '(empty)',
            'OPERATIONS_TOKEN' => '(empty)', 'OPERATIONS_TOKEN_FILE' => '(empty)'];
        try {
            $result = Process::path(base_path())->env($environment)->timeout(30)->run([PHP_BINARY, 'artisan', 'config:cache', '--no-interaction']);
            $diagnostic = preg_replace('/[A-Za-z0-9+\/_=-]{32,}/', '[redacted]', $result->output().$result->errorOutput());
            $this->assertTrue($result->successful(), 'Isolated configuration cache did not build: '.substr($diagnostic, 0, 1000));
            $configuration = require $cache;
            $this->assertSame($first, $configuration['app']['key']);
            $this->assertSame('', $configuration['operations']['token']);
            $this->assertStringNotContainsString($first, $result->output().$result->errorOutput());
            file_put_contents($source, $second);
            $cached = require $cache;
            $this->assertSame($first, $cached['app']['key']);
            $result = Process::path(base_path())->env($environment)->timeout(30)->run([PHP_BINARY, 'artisan', 'config:cache', '--no-interaction']);
            $this->assertTrue($result->successful(), 'Isolated configuration cache did not rebuild.');
            $configuration = require $cache;
            $this->assertSame($second, $configuration['app']['key']);
            $this->assertStringNotContainsString($second, $result->output().$result->errorOutput());
        } finally {
            foreach ([$source, $cache] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($directory);
        }
    }
}
