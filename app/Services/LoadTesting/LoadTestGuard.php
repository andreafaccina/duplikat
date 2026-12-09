<?php

namespace App\Services\LoadTesting;

use App\Jobs\ProcessCopyExecution;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

class LoadTestGuard
{
    private ?string $setupLock = null;

    public function assertConfiguration(string $environment, string $driver, string $database, bool $cached = false): void
    {
        if (! in_array($environment, ['local', 'testing'], true) || $driver !== 'mysql'
            || preg_match('/^duplikat_load_[a-z0-9_]{1,48}$/D', $database) !== 1 || $cached) {
            throw new RuntimeException('load_test_isolation_required');
        }
    }

    public function database(): string
    {
        $connection = DB::connection();
        $this->assertConfiguration(app()->environment(), $connection->getDriverName(), $connection->getDatabaseName(), app()->configurationIsCached());
        $actual = $connection->selectOne('SELECT DATABASE() AS selected_database', [], false);
        if (($actual->selected_database ?? null) !== $connection->getDatabaseName()) {
            throw new RuntimeException('load_test_database_mismatch');
        }

        return $connection->getDatabaseName();
    }

    public function assertEmpty(): string
    {
        $name = $this->database();
        $this->acquireSetupLock($name);
        try {
            $schema = DB::connection()->getSchemaBuilder();
            if ($schema->getTables($name) !== [] || $schema->getViews($name) !== []) {
                throw new RuntimeException('load_test_schema_must_be_empty');
            }
        } catch (\Throwable $exception) {
            $this->release();
            throw $exception;
        }

        return $name;
    }

    protected function acquireSetupLock(string $database): void
    {
        $name = 'duplikat-load-'.substr(hash('sha256', $database), 0, 40);
        $result = DB::connection()->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name], false);
        if ((int) ($result->acquired ?? 0) !== 1) {
            throw new RuntimeException('load_test_setup_already_owned');
        }
        $this->setupLock = $name;
    }

    public function release(): void
    {
        if ($this->setupLock !== null) {
            DB::connection()->selectOne('SELECT RELEASE_LOCK(?) AS released', [$this->setupLock], false);
            $this->setupLock = null;
        }
    }

    public function assertWorker(string $runId): void
    {
        $this->database();
        if (preg_match('/^[a-f0-9-]{36}$/D', $runId) !== 1 || ! DB::table('load_test_runs')->where('id', $runId)->where('state', 'running')->exists()
            || DB::table('trading_accounts')->where('mode', '!=', 'paper')->exists() || DB::table('ctrader_connections')->exists()
            || DB::table('terminal_links')->exists()) {
            throw new RuntimeException('load_test_worker_scope_mismatch');
        }
        foreach (DB::table('jobs')->where('queue', 'copy')->cursor(['payload']) as $row) {
            $job = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            if (($job['displayName'] ?? null) !== ProcessCopyExecution::class
                || ($job['data']['commandName'] ?? null) !== ProcessCopyExecution::class) {
                throw new RuntimeException('load_test_unexpected_job');
            }
        }
    }

    public function disableOutbound(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        config(['mail.default' => 'array', 'cache.default' => 'array', 'queue.default' => 'database',
            'queue.connections.database.connection' => DB::getDefaultConnection(), 'queue.connections.database.table' => 'jobs',
            'queue.connections.database.queue' => 'copy', 'queue.connections.database.retry_after' => 90,
            'ctrader.client_id' => '', 'ctrader.client_secret' => '', 'alerts.enabled' => false]);
    }
}
