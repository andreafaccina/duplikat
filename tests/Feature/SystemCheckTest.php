<?php

namespace Tests\Feature;

use App\Services\SystemChecks;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SystemCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_json_output_is_clean_utc_and_development_warnings_do_not_fail_the_command(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05T12:00:00+02:00'));
        $this->app->detectEnvironment(fn (): string => 'local');
        config(['app.debug' => true, 'app.url' => 'http://localhost', 'session.secure' => false, 'session.driver' => 'array', 'cache.default' => 'array']);

        $code = Artisan::call('system:check', ['--json' => true, '--ansi' => true]);
        $output = Artisan::output();
        $snapshot = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(0, $code);
        $this->assertSame(['status', 'checked_at', 'checks'], array_keys($snapshot));
        $this->assertSame('warning', $snapshot['status']);
        $this->assertSame('2026-12-05T10:00:00+00:00', $snapshot['checked_at']);
        $this->assertStringNotContainsString("\033[", $output);
        $checks = array_column($snapshot['checks'], null, 'code');
        $this->assertSame('ok', $checks['database.schema']['status']);
        $this->assertSame('ok', $checks['database.migrations']['status']);
        $this->assertSame('ok', $checks['queue.copy']['status']);
        $this->assertSame('warning', $checks['application.debug']['status']);
        $this->assertNull($checks['queue.copy']['oldest_ready_age_seconds']);
        $this->assertSame(['count' => 0, 'capped' => false], $checks['queue.copy']['counts']['ready']);
    }

    public function test_production_unsafe_configuration_fails_without_exposing_its_values(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config(['app.debug' => true, 'app.url' => 'http://private-user:PRIVATE_PASSWORD@private-host.test/path?secret=PRIVATE_QUERY',
            'session.secure' => false, 'session.http_only' => false, 'session.same_site' => 'none',
            'session.driver' => 'array', 'cache.default' => 'private-cache']);

        $code = Artisan::call('system:check', ['--json' => true]);
        $output = Artisan::output();
        $snapshot = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $checks = array_column($snapshot['checks'], null, 'code');

        $this->assertSame(1, $code);
        $this->assertSame('failed', $snapshot['status']);
        foreach (['application.debug', 'application.https', 'session.cookies', 'cache.shared', 'session.shared'] as $check) {
            $this->assertSame('failed', $checks[$check]['status']);
        }
        foreach (['private-user', 'PRIVATE_PASSWORD', 'private-host.test', 'PRIVATE_QUERY', 'private-cache'] as $secret) {
            $this->assertStringNotContainsString($secret, $output);
        }
    }

    public function test_secure_shared_configuration_is_reported_without_probing_remote_stores(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config(['app.debug' => false, 'app.url' => 'https://app.example.test', 'session.secure' => true,
            'session.http_only' => true, 'session.same_site' => 'strict', 'session.driver' => 'redis',
            'cache.default' => 'unreachable', 'cache.stores.unreachable' => ['driver' => 'redis', 'connection' => 'private-cache-server']]);
        Cache::shouldReceive('store')->never();
        Cache::shouldReceive('get')->never();
        Cache::shouldReceive('put')->never();
        Cache::shouldReceive('lock')->never();

        $checks = $this->checks();

        foreach (['application.debug', 'application.https', 'session.cookies', 'cache.shared', 'session.shared'] as $check) {
            $this->assertSame('ok', $checks[$check]['status']);
        }
        $this->assertStringContainsString('non sono verificate', $checks['cache.shared']['message']);
        $this->assertSame(DB::connection()->getDriverName() === 'mysql' ? 'ok' : 'failed', $checks['database.driver']['status']);
    }

    #[DataProvider('unsafeQueueConfigurations')]
    public function test_unsafe_queue_configuration_fails_without_reading_another_connection(string $field, mixed $value): void
    {
        config(['queue.connections.database.'.$field => $value]);

        $code = Artisan::call('system:check', ['--json' => true]);
        $output = Artisan::output();
        $checks = array_column(json_decode($output, true, flags: JSON_THROW_ON_ERROR)['checks'], null, 'code');

        $this->assertSame(1, $code);
        $this->assertSame('failed', $checks['queue.atomicity']['status']);
        $this->assertSame('failed', $checks['queue.copy']['status']);
        $this->assertSame('failed', $checks['queue.notifications']['status']);
        $this->assertStringNotContainsString('PRIVATE_QUEUE_CONFIGURATION', $output);
    }

    public static function unsafeQueueConfigurations(): array
    {
        return [
            'different connection' => ['connection', 'PRIVATE_QUEUE_CONFIGURATION'],
            'wrong driver' => ['driver', 'redis'],
            'different table' => ['table', 'PRIVATE_QUEUE_CONFIGURATION'],
            'deferred commit' => ['after_commit', true],
            'retry below export timeout' => ['retry_after', 20],
            'retry equal to export timeout' => ['retry_after', 60],
            'invalid retry' => ['retry_after', '90'],
        ];
    }

    public function test_a_pending_migration_fails_without_applying_it(): void
    {
        DB::table('migrations')->where('migration', '0001_01_01_000000_create_users_table')->delete();

        $checks = $this->checks();

        $this->assertSame('failed', $checks['database.migrations']['status']);
        $this->assertSame(1, $checks['database.migrations']['pending_count']);
        $this->assertDatabaseMissing('migrations', ['migration' => '0001_01_01_000000_create_users_table']);
    }

    public function test_missing_tables_and_migration_registry_fail_without_creating_them(): void
    {
        $original = config('database.default');
        $originalQueue = config('queue.connections.database.connection');
        config(['database.connections.system_check_empty' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true],
            'database.default' => 'system_check_empty', 'queue.connections.database.connection' => null]);
        try {
            $checks = $this->checks();

            $this->assertSame('ok', $checks['database.connection']['status']);
            $this->assertSame('failed', $checks['database.schema']['status']);
            $this->assertContains('jobs', $checks['database.schema']['missing_tables']);
            $this->assertContains('copy_rule_templates', $checks['database.schema']['missing_tables']);
            $this->assertSame('failed', $checks['database.migrations']['status']);
            $this->assertSame('failed', $checks['queue.copy']['status']);
            $this->assertFalse(Schema::hasTable('jobs'));
            $this->assertFalse(Schema::hasTable('migrations'));
        } finally {
            config(['database.default' => $original, 'queue.connections.database.connection' => $originalQueue]);
            DB::purge('system_check_empty');
        }
    }

    public function test_an_incomplete_job_schema_fails_without_attempting_payload_queries(): void
    {
        $original = config('database.default');
        $originalQueue = config('queue.connections.database.connection');
        config(['database.connections.system_check_empty' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true],
            'database.default' => 'system_check_empty', 'queue.connections.database.connection' => null]);
        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue');
        });
        try {
            $checks = $this->checks();

            $this->assertSame('failed', $checks['queue.copy']['status']);
            $this->assertSame('failed', $checks['queue.notifications']['status']);
            $this->assertStringContainsString('schema della coda è incompleto', $checks['queue.copy']['message']);
        } finally {
            config(['database.default' => $original, 'queue.connections.database.connection' => $originalQueue]);
            DB::purge('system_check_empty');
        }
    }

    public function test_database_failures_are_redacted_and_do_not_escape_from_the_json_command(): void
    {
        DB::connection()->beforeExecuting(function (string $query): void {
            if ($query === 'SELECT 1') {
                throw new RuntimeException('PRIVATE_DSN password=PRIVATE_PASSWORD owner@private.example.test');
            }
        });

        $code = Artisan::call('system:check', ['--json' => true]);
        $output = Artisan::output();
        $snapshot = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $checks = array_column($snapshot['checks'], null, 'code');

        $this->assertSame(1, $code);
        $this->assertSame('failed', $checks['database.connection']['status']);
        $this->assertArrayNotHasKey('queue.copy', $checks);
        foreach (['PRIVATE_DSN', 'PRIVATE_PASSWORD', 'owner@private.example.test', RuntimeException::class, 'trace'] as $secret) {
            $this->assertStringNotContainsString($secret, $output);
        }
    }

    public function test_schema_migration_and_queue_query_failures_remain_redacted_after_a_successful_connection(): void
    {
        DB::connection()->beforeExecuting(function (string $query): void {
            if ($query !== 'SELECT 1') {
                throw new RuntimeException('PRIVATE_SCHEMA_DSN password=PRIVATE_PASSWORD owner@private.example.test');
            }
        });

        $code = Artisan::call('system:check', ['--json' => true]);
        $output = Artisan::output();
        $checks = array_column(json_decode($output, true, flags: JSON_THROW_ON_ERROR)['checks'], null, 'code');

        $this->assertSame(1, $code);
        $this->assertSame('ok', $checks['database.connection']['status']);
        foreach (['database.schema', 'database.migrations', 'queue.copy', 'queue.notifications'] as $check) {
            $this->assertSame('failed', $checks[$check]['status']);
        }
        foreach (['PRIVATE_SCHEMA_DSN', 'PRIVATE_PASSWORD', 'owner@private.example.test', RuntimeException::class, 'trace'] as $secret) {
            $this->assertStringNotContainsString($secret, $output);
        }
    }

    public function test_queue_categories_boundaries_age_and_non_domain_queues_are_separate(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05T10:00:00Z'));
        $this->job('copy', 0, null, 60);
        $this->job('copy', 1, null, 1000);
        $this->job('copy', 0, 89, 500);
        $this->job('copy', 0, 90, 500);
        $this->job('notifications', -61, null, 1000);
        $this->job('private-queue-name', 0, null, 5000);

        $checks = $this->checks();

        $this->assertSame('warning', $checks['queue.copy']['status']);
        $this->assertSame(['ready' => ['count' => 1, 'capped' => false], 'delayed' => ['count' => 1, 'capped' => false],
            'reserved' => ['count' => 1, 'capped' => false], 'expired' => ['count' => 1, 'capped' => false]], $checks['queue.copy']['counts']);
        $this->assertSame(0, $checks['queue.copy']['oldest_ready_age_seconds']);
        $this->assertSame('warning', $checks['queue.notifications']['status']);
        $this->assertSame(61, $checks['queue.notifications']['oldest_ready_age_seconds']);
        $this->assertArrayNotHasKey('queue.private-queue-name', $checks);
    }

    public function test_ready_age_uses_availability_and_staleness_begins_after_sixty_seconds(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05T10:00:00Z'));
        $this->job('copy', -60, null, 5000);
        $this->job('notifications', -61, null, 5000);

        $checks = $this->checks();

        $this->assertSame('ok', $checks['queue.copy']['status']);
        $this->assertSame(60, $checks['queue.copy']['oldest_ready_age_seconds']);
        $this->assertSame('warning', $checks['queue.notifications']['status']);
        $this->assertSame(61, $checks['queue.notifications']['oldest_ready_age_seconds']);
    }

    public function test_queue_counts_are_capped_and_snapshots_do_not_read_payloads_or_change_state(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Mail::fake();
        $rows = array_fill(0, 1001, ['queue' => 'copy', 'payload' => 'PRIVATE_JOB_PAYLOAD', 'attempts' => 0,
            'reserved_at' => null, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('jobs')->insert($chunk);
        }
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $snapshot = app(SystemChecks::class)->snapshot();
        $checks = array_column($snapshot['checks'], null, 'code');

        $this->assertSame(['count' => 1000, 'capped' => true], $checks['queue.copy']['counts']['ready']);
        $this->assertSame('warning', $checks['queue.copy']['status']);
        foreach ($queries as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|create|drop|alter|replace|truncate|vacuum)\b/i', $query);
            $this->assertStringNotContainsString('payload', strtolower($query));
        }
        $this->assertStringNotContainsString('PRIVATE_JOB_PAYLOAD', json_encode($snapshot, JSON_THROW_ON_ERROR));
        $this->assertDatabaseCount('jobs', 1001);
        $this->assertDatabaseCount('audit_entries', 0);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Http::assertNothingSent();
    }

    public function test_private_export_storage_configuration_is_checked_without_exposing_its_name(): void
    {
        config(['reports.export_disk' => 'PRIVATE_UNSAFE_DISK']);

        $code = Artisan::call('system:check', ['--json' => true]);
        $output = Artisan::output();
        $checks = array_column(json_decode($output, true, flags: JSON_THROW_ON_ERROR)['checks'], null, 'code');

        $this->assertSame(1, $code);
        $this->assertSame('failed', $checks['reports.storage']['status']);
        $this->assertStringNotContainsString('PRIVATE_UNSAFE_DISK', $output);
    }

    public function test_exports_backlog_has_an_independent_bounded_queue_snapshot(): void
    {
        $this->freezeTime();
        $this->job('exports', -61, null, 5000);

        $checks = $this->checks();

        $this->assertSame('warning', $checks['queue.exports']['status']);
        $this->assertSame(['count' => 1, 'capped' => false], $checks['queue.exports']['counts']['ready']);
        $this->assertSame(61, $checks['queue.exports']['oldest_ready_age_seconds']);
        $this->assertSame('ok', $checks['queue.copy']['status']);
        $this->assertSame('ok', $checks['queue.notifications']['status']);
    }

    public function test_human_output_explains_the_operational_limits(): void
    {
        $this->freezeTime();
        $this->job('copy', -12, null, 5000);

        $this->artisan('system:check')->expectsOutputToContain('Controlli locali:')
            ->expectsTable(['Coda', 'Disponibili', 'Differiti', 'Riservati', 'Prenotazioni scadute', 'Attesa disponibile'], [
                ['copy', '1', '0', '0', '0', '12 s'], ['notifications', '0', '0', '0', '0', '—'], ['exports', '0', '0', '0', '0', '—'],
            ])->expectsOutputToContain('Questo controllo non certifica worker')->assertSuccessful();
    }

    /** @return array<string, array<string, mixed>> */
    private function checks(): array
    {
        return array_column(app(SystemChecks::class)->snapshot()['checks'], null, 'code');
    }

    private function job(string $queue, int $availableIn, ?int $reservedAgo, int $createdAgo): void
    {
        DB::table('jobs')->insert(['queue' => $queue, 'payload' => 'PRIVATE_JOB_PAYLOAD', 'attempts' => 0,
            'reserved_at' => $reservedAgo === null ? null : now()->getTimestamp() - $reservedAgo,
            'available_at' => now()->getTimestamp() + $availableIn, 'created_at' => now()->getTimestamp() - $createdAgo]);
    }
}
