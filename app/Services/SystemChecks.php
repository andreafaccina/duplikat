<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

class SystemChecks
{
    private const int QueueCountLimit = 1000;

    private const int QueueStaleSeconds = 60;

    private const array RequiredTables = [
        'users', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
        'trading_accounts', 'copy_rules', 'copy_rule_templates', 'trade_events', 'copy_executions', 'paper_positions', 'audit_entries',
        'terminal_links', 'terminal_snapshots', 'terminal_copies', 'terminal_commands',
        'terminal_event_streams', 'terminal_master_events',
        'ctrader_connections', 'ctrader_symbols', 'ctrader_copies', 'ctrader_commands',
        'ctrader_financial_cursors',
        'broker_position_snapshots', 'master_position_states', 'ctrader_pending_orders',
        'terminal_netting_ledgers', 'terminal_netting_allocations', 'terminal_netting_commands', 'runtime_heartbeats',
        'financial_deals', 'financial_deal_revisions', 'financial_sync_windows', 'financial_equity_snapshots',
        'billing_plans', 'billing_subscriptions', 'billing_checkouts', 'billing_invoices', 'billing_webhook_events',
        'billing_plan_changes', 'billing_refunds', 'billing_receipts',
        'billing_usage_periods', 'billing_usages', 'billing_provider_settings', 'billing_mandates', 'billing_renewals', 'operational_alerts', 'report_exports',
    ];

    public function __construct(private Migrator $migrator) {}

    /** @return list<string> */
    public static function requiredTables(): array
    {
        return self::RequiredTables;
    }

    /** @return array{status: string, checked_at: string, checks: list<array<string, mixed>>} */
    public function snapshot(): array
    {
        $now = CarbonImmutable::now('UTC');
        $production = app()->isProduction();
        $checks = $this->configuration($production);
        try {
            $privateExports = app(ReportExports::class)->storageConfigured();
        } catch (Throwable) {
            $privateExports = false;
        }
        $checks[] = $this->result('reports.storage', $privateExports ? 'ok' : 'failed', $privateExports
            ? 'Il disco export è configurato come locale privato senza URL pubblico; disponibilità e condivisione tra processi non sono verificate.'
            : 'Configurare un disco export locale privato, senza URL pubblico o servizio di download diretto.');
        $compatible = $this->queueCompatible();
        $checks[] = $this->result('queue.atomicity', $compatible ? 'ok' : 'failed', $compatible
            ? 'La coda database usa la connessione del ledger, inserimento transazionale e retry superiore al timeout dei worker previsti.'
            : 'La configurazione della coda database non rispetta connessione, tabella, commit o intervallo di retry richiesti dal ledger.');
        try {
            $connection = DB::connection();
            $connection->selectFromWriteConnection('SELECT 1');
            $checks[] = $this->result('database.connection', 'ok', 'Il database del ledger risponde a una lettura sul primario.');
        } catch (Throwable) {
            $checks[] = $this->result('database.connection', 'failed', 'Il database del ledger non è leggibile; verificare configurazione e disponibilità.');

            return $this->finish($checks, $now);
        }
        $driver = $connection->getDriverName();
        $checks[] = $this->result('database.driver', $driver === 'mysql' ? 'ok' : ($production ? 'failed' : 'warning'), $driver === 'mysql'
            ? 'Il database è configurato con il driver MySQL richiesto in produzione.'
            : 'Il driver corrente è destinato allo sviluppo; la produzione richiede MySQL con InnoDB.');
        $checks[] = $this->schema($connection, $driver);
        $checks[] = $this->migrations();
        foreach (['copy', 'notifications', 'exports'] as $queue) {
            $checks[] = $this->queue($connection, $queue, $now, $compatible);
        }

        return $this->finish($checks, $now);
    }

    /** @return list<array<string, mixed>> */
    private function configuration(bool $production): array
    {
        $unsafe = $production ? 'failed' : 'warning';
        $url = config('app.url');
        $parts = is_string($url) ? parse_url($url) : false;
        $https = is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https' && ! empty($parts['host'])
            && ! isset($parts['user']) && ! isset($parts['pass']);
        $cookies = config('session.secure') === true && config('session.http_only') === true
            && in_array(config('session.same_site'), ['lax', 'strict'], true);
        $store = config('cache.default');
        $cacheDriver = is_string($store) ? config('cache.stores.'.$store.'.driver') : null;
        $sharedCache = in_array($cacheDriver, ['database', 'redis', 'memcached', 'dynamodb'], true);
        $sharedSessions = in_array(config('session.driver'), ['database', 'redis', 'memcached', 'dynamodb'], true);

        return [
            $this->result('application.debug', config('app.debug') === false ? 'ok' : $unsafe,
                config('app.debug') === false ? 'La modalità debug è disattivata.' : 'Disattivare la modalità debug prima del rilascio pubblico.'),
            $this->result('application.https', $https ? 'ok' : $unsafe,
                $https ? 'L’URL applicativo è configurato con HTTPS; la terminazione TLS non è verificata.' : 'Configurare un URL HTTPS senza credenziali prima del rilascio pubblico.'),
            $this->result('session.cookies', $cookies ? 'ok' : $unsafe,
                $cookies ? 'Cookie di sessione configurati secure, httpOnly e SameSite lax/strict.' : 'Impostare cookie secure, httpOnly e SameSite lax/strict prima del rilascio pubblico.'),
            $this->result('cache.shared', $sharedCache ? 'ok' : $unsafe,
                $sharedCache ? 'È configurato un driver cache condiviso con supporto lock; raggiungibilità e topologia non sono verificate.' : 'Configurare una cache condivisa con lock per coordinare repliche e scheduler.'),
            $this->result('session.shared', $sharedSessions ? 'ok' : $unsafe,
                $sharedSessions ? 'È configurato un driver sessioni condiviso; raggiungibilità e topologia non sono verificate.' : 'Configurare uno store sessioni condiviso prima di usare più repliche.'),
        ];
    }

    public function queueCompatible(): bool
    {
        $queue = config('queue.connections.database', []);
        if (! is_array($queue)) {
            return false;
        }

        return ($queue['driver'] ?? null) === 'database'
            && ($queue['connection'] ?? config('database.default')) === config('database.default')
            && ($queue['table'] ?? null) === 'jobs' && ($queue['after_commit'] ?? null) === false
            && is_int($queue['retry_after'] ?? null) && $queue['retry_after'] > 60;
    }

    /** @return array<string, mixed> */
    private function schema(Connection $connection, string $driver): array
    {
        try {
            $tables = $connection->getSchemaBuilder()->getTables(match ($driver) {
                'mysql' => $connection->getDatabaseName(),
                'sqlite' => 'main',
                default => null,
            });
            $prefix = $connection->getTablePrefix();
            $indexed = array_column($tables, null, 'name');
            $missing = [];
            $nonTransactional = [];
            foreach (self::RequiredTables as $name) {
                $table = $indexed[$prefix.$name] ?? null;
                if ($table === null) {
                    $missing[] = $name;
                } elseif ($driver === 'mysql' && strtolower((string) $table['engine']) !== 'innodb') {
                    $nonTransactional[] = $name;
                }
            }
            $valid = $missing === [] && $nonTransactional === [];

            return $this->result('database.schema', $valid ? 'ok' : 'failed', $valid
                ? ($driver === 'mysql' ? 'Le tabelle richieste sono presenti e usano InnoDB.' : 'Le tabelle richieste sono presenti; InnoDB va verificato nell’ambiente MySQL.')
                : 'Mancano tabelle richieste oppure alcune tabelle MySQL non usano InnoDB.',
                ['missing_tables' => $missing, 'non_transactional_tables' => $nonTransactional]);
        } catch (Throwable) {
            return $this->result('database.schema', 'failed', 'Impossibile verificare lo schema del ledger.');
        }
    }

    /** @return array<string, mixed> */
    private function migrations(): array
    {
        try {
            return $this->migrator->usingConnection(config('database.default'), function (): array {
                if (! $this->migrator->repositoryExists()) {
                    return $this->result('database.migrations', 'failed', 'Il registro delle migrazioni non è disponibile.');
                }
                $files = $this->migrator->getMigrationFiles(array_merge([database_path('migrations')], $this->migrator->paths()));
                $pending = count(array_diff(array_keys($files), $this->migrator->getRepository()->getRan()));

                return $this->result('database.migrations', $pending === 0 ? 'ok' : 'failed', $pending === 0
                    ? 'Non risultano migrazioni applicative pendenti.' : 'Sono presenti migrazioni da applicare prima di usare questa versione.', ['pending_count' => $pending]);
            });
        } catch (Throwable) {
            return $this->result('database.migrations', 'failed', 'Impossibile leggere lo stato delle migrazioni.');
        }
    }

    /** @return array<string, mixed> */
    private function queue(Connection $connection, string $queue, CarbonImmutable $now, bool $compatible): array
    {
        $code = 'queue.'.$queue;
        if (! $compatible) {
            return $this->result($code, 'failed', 'Snapshot non disponibile: la configurazione della coda richiede correzione.');
        }
        try {
            if (! $connection->getSchemaBuilder()->hasColumns('jobs', ['id', 'queue', 'reserved_at', 'available_at', 'created_at'])) {
                return $this->result($code, 'failed', 'Snapshot non disponibile: lo schema della coda è incompleto.');
            }
            $timestamp = $now->getTimestamp();
            $expiredAt = $timestamp - config('queue.connections.database.retry_after');
            $base = $connection->table('jobs')->useWritePdo()->where('queue', $queue);
            $ready = (clone $base)->whereNull('reserved_at')->where('available_at', '<=', $timestamp);
            $counts = [
                'ready' => $this->boundedCount(clone $ready),
                'delayed' => $this->boundedCount((clone $base)->whereNull('reserved_at')->where('available_at', '>', $timestamp)),
                'reserved' => $this->boundedCount((clone $base)->where('reserved_at', '>', $expiredAt)),
                'expired' => $this->boundedCount((clone $base)->whereNotNull('reserved_at')->where('reserved_at', '<=', $expiredAt)),
            ];
            $oldest = $ready->orderBy('available_at')->orderBy('id')->value('available_at');
            $age = $oldest === null ? null : max(0, $timestamp - (int) $oldest);
            $warning = ($age !== null && $age > self::QueueStaleSeconds) || $counts['expired']['count'] > 0
                || in_array(true, array_column($counts, 'capped'), true);

            return $this->result($code, $warning ? 'warning' : 'ok',
                'Snapshot della coda database; non dimostra che un worker sia attivo o che una consegna sia riuscita.',
                ['queue' => $queue, 'counts' => $counts, 'count_limit' => self::QueueCountLimit,
                    'oldest_ready_age_seconds' => $age, 'stale_after_seconds' => self::QueueStaleSeconds]);
        } catch (Throwable) {
            return $this->result($code, 'failed', 'Impossibile leggere lo snapshot della coda database.');
        }
    }

    /** @return array{count: int, capped: bool} */
    private function boundedCount(Builder $query): array
    {
        $count = $query->limit(self::QueueCountLimit + 1)->get(['id'])->count();

        return ['count' => min(self::QueueCountLimit, $count), 'capped' => $count > self::QueueCountLimit];
    }

    /** @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private function result(string $code, string $status, string $message, array $metadata = []): array
    {
        return ['code' => $code, 'status' => $status, 'message' => $message, ...$metadata];
    }

    /** @param list<array<string, mixed>> $checks
     * @return array{status: string, checked_at: string, checks: list<array<string, mixed>>}
     */
    private function finish(array $checks, CarbonImmutable $now): array
    {
        $statuses = array_column($checks, 'status');

        return ['status' => in_array('failed', $statuses, true) ? 'failed' : (in_array('warning', $statuses, true) ? 'warning' : 'ok'),
            'checked_at' => $now->toIso8601String(), 'checks' => $checks];
    }
}
