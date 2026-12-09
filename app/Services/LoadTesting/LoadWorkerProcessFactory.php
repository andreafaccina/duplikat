<?php

namespace App\Services\LoadTesting;

use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

class LoadWorkerProcessFactory
{
    public function start(string $runId, int $timeout): InvokedProcess
    {
        if (preg_match('/^[a-f0-9-]{36}$/D', $runId) !== 1 || $timeout < 1 || $timeout > 60) {
            throw new RuntimeException('load_test_invalid_worker');
        }
        $connection = DB::connection()->getConfig();
        $environment = ['APP_ENV' => app()->environment(), 'APP_KEY' => (string) config('app.key'), 'APP_KEY_FILE' => '', 'APP_PREVIOUS_KEYS' => '', 'APP_PREVIOUS_KEYS_FILE' => '',
            'APP_CONFIG_CACHE' => '.codex/load-config-'.$runId.'.php', 'DB_CONNECTION' => 'mysql', 'DB_URL' => '',
            'DB_HOST' => (string) ($connection['host'] ?? '127.0.0.1'), 'DB_PORT' => (string) ($connection['port'] ?? 3306),
            'DB_DATABASE' => (string) $connection['database'], 'DB_USERNAME' => (string) ($connection['username'] ?? ''),
            'DB_PASSWORD' => (string) ($connection['password'] ?? ''), 'DB_PASSWORD_FILE' => '', 'DB_SOCKET' => (string) ($connection['unix_socket'] ?? ''),
            'QUEUE_CONNECTION' => 'database', 'DB_QUEUE_CONNECTION' => 'mysql', 'DB_QUEUE_TABLE' => 'jobs', 'DB_QUEUE' => 'copy',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array', 'MAIL_USERNAME' => '', 'MAIL_PASSWORD' => '', 'MAIL_PASSWORD_FILE' => '',
            'REDIS_PASSWORD' => '', 'REDIS_PASSWORD_FILE' => '', 'CTRADER_CLIENT_ID' => '', 'CTRADER_CLIENT_SECRET' => '', 'CTRADER_CLIENT_SECRET_FILE' => '',
            'STRIPE_SECRET' => '', 'STRIPE_SECRET_FILE' => '', 'STRIPE_WEBHOOK_SECRET' => '', 'STRIPE_WEBHOOK_SECRET_FILE' => '',
            'PAYPAL_CLIENT_ID' => '', 'PAYPAL_SECRET' => '', 'PAYPAL_SECRET_FILE' => '', 'PAYPAL_WEBHOOK_ID' => '',
            'AXERVE_SHOP_LOGIN' => '', 'AXERVE_API_KEY' => '', 'AXERVE_API_KEY_FILE' => '', 'OPERATIONS_TOKEN' => '', 'OPERATIONS_TOKEN_FILE' => '',
            'TERMINAL_GATEWAY_WAKE_URL' => '', 'TERMINAL_GATEWAY_WAKE_TOKEN' => '', 'TERMINAL_GATEWAY_WAKE_TOKEN_FILE' => '', 'POSTMARK_API_KEY' => '', 'RESEND_API_KEY' => '',
            'AWS_ACCESS_KEY_ID' => '', 'AWS_SECRET_ACCESS_KEY' => '', 'SLACK_BOT_USER_OAUTH_TOKEN' => ''];
        foreach ($environment as $key => $value) {
            if ($value === '') {
                $environment[$key] = '(empty)';
            }
        }

        return Process::path(base_path())->forever()->quietly()->env($environment)->start([PHP_BINARY, base_path('artisan'), 'system:load-worker', $runId,
            '--timeout='.(string) $timeout, '--no-interaction', '--no-ansi']);
    }

    public function stop(InvokedProcess $process, string $runId): void
    {
        $command = $process->command();
        if (! str_contains($command, 'system:load-worker') || ! str_contains($command, $runId)) {
            throw new RuntimeException('load_test_refused_unowned_process');
        }
        $process->stop(0);
    }
}
