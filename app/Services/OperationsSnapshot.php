<?php

namespace App\Services;

use App\Http\Middleware\TrustedProxies;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class OperationsSnapshot
{
    private const LIMIT = 1000;

    public function __construct(private Migrator $migrator, private ReportExports $exports, private SystemChecks $systemChecks) {}

    /** Dependency readiness; worker/broker health is observed separately and never gates container startup. */
    public function ready(): array
    {
        $checks = [];
        $decode = fn (string $key): string => str_starts_with($key, 'base64:') ? (base64_decode(substr($key, 7), true) ?: '') : $key;
        try {
            $encrypter = new Encrypter($decode(config('app.key')), config('app.cipher'));
            $encrypter->previousKeys(array_map($decode, config('app.previous_keys', [])));
            $checks['encryption'] = true;
        } catch (Throwable) {
            $checks['encryption'] = false;
        }
        $checks['configuration'] = $checks['encryption'];
        if (app()->isProduction()) {
            $checks['configuration'] = $checks['configuration'] && config('app.debug') === false
                && parse_url((string) config('app.url'), PHP_URL_SCHEME) === 'https'
                && preg_match('/^[A-Za-z0-9_-]{32,256}$/D', (string) config('operations.token')) === 1
                && TrustedProxies::configured() !== []
                && config('session.secure') === true && config('session.driver') === 'database'
                && config('cache.default') === 'database' && config('database.default') === 'mysql';
            $checks['queue_configuration'] = config('queue.default') === 'database' && $this->systemChecks->queueCompatible()
                && (int) config('queue.connections.database.retry_after') > 65;
            $checks['session_configuration'] = config('session.http_only') === true
                && in_array(config('session.same_site'), ['lax', 'strict'], true);
        }
        try {
            DB::connection()->selectFromWriteConnection('SELECT 1');
            $checks['database'] = true;
        } catch (Throwable) {
            $checks['database'] = false;
        }
        $checks['schema'] = $checks['migrations'] = false;
        if ($checks['database']) {
            try {
                $connection = DB::connection();
                $schema = $connection->getSchemaBuilder()->getTables($connection->getDriverName() === 'mysql' ? $connection->getDatabaseName() : 'main');
                $tables = array_column($schema, null, 'name');
                $checks['schema'] = true;
                foreach (SystemChecks::requiredTables() as $name) {
                    $table = $tables[$connection->getTablePrefix().$name] ?? null;
                    if ($table === null || ($connection->getDriverName() === 'mysql' && strtolower((string) $table['engine']) !== 'innodb')) {
                        $checks['schema'] = false;
                    }
                }
                $checks['migrations'] = $this->migrator->repositoryExists()
                    && array_diff(array_keys($this->migrator->getMigrationFiles(array_merge([database_path('migrations')], $this->migrator->paths()))), $this->migrator->getRepository()->getRan()) === [];
            } catch (Throwable) {
                $checks['schema'] = $checks['migrations'] = false;
            }
        }
        if (app()->isProduction() && config('operations.enforce_runtime_role', true)) {
            $checks['runtime_privileges'] = false;
            if ($checks['database'] && DB::connection()->getDriverName() === 'mysql' && ! config('database.connections.mysql.url')) {
                try {
                    $grants = array_map(fn ($row): string => (string) array_values((array) $row)[0], DB::connection()->selectFromWriteConnection('SHOW GRANTS'));
                    $checks['runtime_privileges'] = self::runtimeGrantsAllowed($grants, DB::connection()->getDatabaseName());
                } catch (Throwable) {
                    $checks['runtime_privileges'] = false;
                }
            }
        }
        try {
            $disk = config('filesystems.disks.'.config('reports.export_disk', 'report_exports'));
            $checks['private_storage'] = $this->exports->storageConfigured() && is_array($disk) && is_string($disk['root'] ?? null)
                && is_dir($disk['root']) && is_writable($disk['root']);
        } catch (Throwable) {
            $checks['private_storage'] = false;
        }

        return ['status' => in_array(false, $checks, true) ? 'not_ready' : 'ready', 'checked_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            'checks' => array_map(fn (string $name, bool $ok): array => ['name' => $name, 'status' => $ok ? 'ok' : 'failed'], array_keys($checks), array_values($checks))];
    }

    /** Direct grants are deliberate: active role expansion or global privileges cannot be inferred safely. */
    public static function runtimeGrantsAllowed(array $grants, string $database): bool
    {
        $found = [];
        foreach ($grants as $grant) {
            if (! is_string($grant) || preg_match('/^GRANT (.+) ON (.+) TO /D', $grant, $matches) !== 1 || str_contains($grant, 'WITH GRANT OPTION')) {
                return false;
            }
            $privileges = array_map('trim', explode(',', strtoupper($matches[1])));
            if ($matches[2] === '*.*' && $privileges === ['USAGE']) {
                continue;
            }
            if ($matches[2] !== '`'.str_replace('`', '``', $database).'`.*' || array_diff($privileges, ['SELECT', 'INSERT', 'UPDATE', 'DELETE']) !== []) {
                return false;
            }
            $found = array_unique([...$found, ...$privileges]);
        }

        return count($found) === 4;
    }

    public function metrics(): string
    {
        $ready = $this->ready();
        $lines = ['# HELP duplikat_ready Dependency readiness, not broker or throughput certification.', '# TYPE duplikat_ready gauge', 'duplikat_ready '.($ready['status'] === 'ready' ? '1' : '0')];
        $capped = false;
        $available = collect($ready['checks'])->firstWhere('name', 'schema')['status'] === 'ok';
        if (! $available) {
            throw new RuntimeException('Metrics storage unavailable.');
        }
        $lines[] = '# TYPE duplikat_jobs gauge';
        $lines[] = '# TYPE duplikat_queue_oldest_ready_seconds gauge';
        foreach (['copy', 'notifications', 'exports'] as $queue) {
            $base = DB::table('jobs')->useWritePdo()->where('queue', $queue);
            $states = ['ready' => (clone $base)->whereNull('reserved_at')->where('available_at', '<=', now()->getTimestamp()),
                'delayed' => (clone $base)->whereNull('reserved_at')->where('available_at', '>', now()->getTimestamp()),
                'reserved' => (clone $base)->whereNotNull('reserved_at')];
            foreach ($states as $state => $query) {
                $count = $available ? $query->limit(self::LIMIT + 1)->get(['id'])->count() : 0;
                $capped = $capped || $count > self::LIMIT;
                $lines[] = 'duplikat_jobs{queue="'.$queue.'",state="'.$state.'"} '.min($count, self::LIMIT);
            }
            $oldest = $available ? $states['ready']->orderBy('available_at')->orderBy('id')->value('available_at') : null;
            $lines[] = 'duplikat_queue_oldest_ready_seconds{queue="'.$queue.'"} '.($oldest === null ? 0 : max(0, now()->getTimestamp() - (int) $oldest));
        }
        $lines[] = '# TYPE duplikat_runtime_instances gauge';
        $heartbeats = $available ? DB::table('runtime_heartbeats')->useWritePdo()->where('status', 'running')->where('expires_at', '>', now())->limit(501)->get(['component', 'details']) : collect();
        $capped = $capped || $heartbeats->count() > 500;
        foreach (RuntimeHeartbeat::COMPONENTS as $component) {
            foreach ($component === 'queue_worker' ? ['copy', 'notifications', 'exports'] : [''] as $queue) {
                $count = $heartbeats->take(500)->filter(function ($heartbeat) use ($component, $queue): bool {
                    $details = json_decode($heartbeat->details ?? '{}', true);

                    return $heartbeat->component === $component && ($queue === '' || ($details['queue'] ?? null) === $queue);
                })->count();
                $lines[] = 'duplikat_runtime_instances{component="'.$component.'",queue="'.$queue.'"} '.$count;
            }
        }
        $lines[] = '# TYPE duplikat_ctrader_connections gauge';
        foreach (['active', 'leased', 'stale'] as $state) {
            $query = DB::table('ctrader_connections')->useWritePdo()->where('status', '!=', 'revoked')->whereNotNull('access_token');
            if ($state === 'leased') {
                $query->where('lease_expires_at', '>', now());
            } elseif ($state === 'stale') {
                $query->where(fn ($query) => $query->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<=', now()));
            }
            $count = $available ? $query->limit(self::LIMIT + 1)->get(['id'])->count() : 0;
            $capped = $capped || $count > self::LIMIT;
            $lines[] = 'duplikat_ctrader_connections{state="'.$state.'"} '.min($count, self::LIMIT);
        }
        $lines[] = '# TYPE duplikat_metrics_capped gauge';
        $lines[] = 'duplikat_metrics_capped '.($capped ? '1' : '0');

        return implode("\n", $lines)."\n";
    }
}
