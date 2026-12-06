<?php

namespace Tests\Feature;

use App\Jobs\GenerateReportExport;
use App\Models\AuditEntry;
use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\CTraderCommand;
use App\Models\ReportExport;
use App\Models\TerminalCommand;
use App\Models\TradeEvent;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\ReportExports;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ReportExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['reports.export_disk' => 'report_exports', 'reports.max_rows' => 100000, 'reports.max_bytes' => 67108864,
            'reports.active_per_user' => 2, 'reports.chunk_size' => 500,
            'filesystems.disks.report_exports' => ['driver' => 'local', 'root' => storage_path('app/report-exports'),
                'serve' => false, 'visibility' => 'private', 'throw' => true]]);
        Storage::fake('report_exports');
    }

    #[DataProvider('sources')]
    public function test_source_rows_export_with_exact_units_and_the_frozen_id_range(string $source, string $unit, string $volume): void
    {
        $command = $this->source($source);
        $export = $this->request($command->user_id, $source);
        if ($source === 'terminals') {
            $this->duplicate($command, 1);
        }

        $this->runExport($export);

        $this->assertSame('ready', $export->fresh()->status);
        $this->assertSame(1, $export->fresh()->rows);
        $content = Storage::disk('report_exports')->get($export->file_key);
        $this->assertSame(strlen($content), $export->fresh()->bytes);
        $rows = $this->csv($content);
        $this->assertCount(1, $rows);
        $this->assertSame((string) $command->id, $rows[0]['id']);
        $this->assertSame($source, $rows[0]['source']);
        $this->assertSame($unit, $rows[0]['volume_unit']);
        $this->assertSame($volume, $rows[0]['volume']);
    }

    public static function sources(): array
    {
        return [['paper', 'lots', '0.100000'], ['terminals', 'lots', '0.100000'], ['ctrader', 'broker_units', '10000.00']];
    }

    public function test_keyset_chunks_preserve_equal_timestamps_and_export_more_than_the_immediate_limit(): void
    {
        $command = $this->source('terminals');
        $this->duplicate($command, 10000);
        $export = $this->request($command->user_id);
        $expected = DB::table('terminal_commands')->where('user_id', $command->user_id)->orderByDesc('id')->pluck('id')->map(strval(...))->all();

        $this->runExport($export);

        $this->assertSame('ready', $export->fresh()->status);
        $this->assertSame(10001, $export->fresh()->rows);
        $stream = Storage::disk('report_exports')->readStream($export->file_key);
        try {
            fread($stream, 3);
            $idColumn = array_search('id', fgetcsv($stream, escape: ''), true);
            $this->assertIsInt($idColumn);
            $actual = [];
            while (($cells = fgetcsv($stream, escape: '')) !== false) {
                $actual[] = $cells[$idColumn];
            }
            $this->assertSame($expected, $actual);
        } finally {
            fclose($stream);
        }
    }

    public function test_generation_protects_csv_formulas_and_never_mutates_or_locks_trading_state(): void
    {
        $command = $this->source('terminals');
        TradingAccount::whereKey($command->copy->rule->master_account_id)->update(['name' => '  =SUM(1,2)']);
        $command->update(['payload' => ['secret_marker' => 'PRIVATE_COMMAND_PAYLOAD']]);
        $export = $this->request($command->user_id);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });
        Http::preventStrayRequests();
        Mail::fake();

        $this->runExport($export);

        $content = Storage::disk('report_exports')->get($export->file_key);
        $this->assertSame("\t  =SUM(1,2)", $this->csv($content)[0]['master_name']);
        $this->assertStringNotContainsString('PRIVATE_COMMAND_PAYLOAD', $content);
        foreach ($queries as $query) {
            $this->assertDoesNotMatchRegularExpression('/(?:update|insert into|delete from)\s+["`]?\b(users|terminal_commands|terminal_copies|billing_usages|paper_positions)\b/', $query);
            $this->assertFalse(str_contains($query, 'users') && str_contains($query, 'for update'));
        }
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_changed_statuses_are_read_at_generation_and_foreign_parents_are_excluded(): void
    {
        $command = $this->source('terminals');
        $export = $this->request($command->user_id);
        $command->update(['status' => 'rejected']);
        $this->runExport($export);
        $this->assertSame('rejected', $this->csv(Storage::disk('report_exports')->get($export->file_key))[0]['status']);
        $second = $this->request($command->user_id);
        $command->copy->rule->update(['user_id' => User::factory()->create()->id]);

        $this->runExport($second);

        $this->assertSame([], $this->csv(Storage::disk('report_exports')->get($second->file_key)));
    }

    #[DataProvider('limits')]
    public function test_size_limits_fail_without_publishing_a_partial_file(string $field, int $limit, string $error): void
    {
        $command = $this->source('terminals');
        $this->duplicate($command, 2);
        $export = $this->request($command->user_id);
        config(['reports.'.$field => $limit]);

        $this->runExport($export);

        $this->assertSame('failed', $export->fresh()->status);
        $this->assertSame($error, $export->fresh()->error_code);
        $this->assertSame(0, $export->fresh()->rows);
        Storage::disk('report_exports')->assertMissing($export->file_key);
    }

    public static function limits(): array
    {
        return [['max_rows', 2, 'row_limit_exceeded'], ['max_bytes', 16, 'byte_limit_exceeded']];
    }

    public function test_duplicate_jobs_and_failure_callbacks_preserve_a_ready_file(): void
    {
        $command = $this->source('terminals');
        $export = $this->request($command->user_id);
        $job = new GenerateReportExport($export->id, 1, $export->run_token);
        $job->handle(app(ReportExports::class));
        $content = Storage::disk('report_exports')->get($export->file_key);

        $job->handle(app(ReportExports::class));
        $job->failed(new RuntimeException('PRIVATE_FAILURE'));

        $this->assertSame('ready', $export->fresh()->status);
        $this->assertSame($content, Storage::disk('report_exports')->get($export->file_key));
        $this->assertSame(1, AuditEntry::where('action', 'report_export.ready')->count());
        $this->assertSame(0, AuditEntry::where('action', 'report_export.failed')->count());
    }

    public function test_an_exception_after_publication_commit_never_deletes_the_ready_file(): void
    {
        $command = $this->source('terminals');
        $export = $this->request($command->user_id);
        $throw = true;
        Event::listen(TransactionCommitted::class, function () use ($export, &$throw): void {
            if ($throw && ReportExport::findOrFail($export->id)->status === 'ready') {
                $throw = false;
                throw new RuntimeException('PRIVATE_COMMIT_ACK_FAILURE');
            }
        });

        $this->runExport($export);

        $this->assertSame('ready', $export->fresh()->status);
        $file = app(ReportExports::class)->download($command->user_id, $export->id);
        $this->assertStringContainsString('source_symbol', stream_get_contents($file['stream']));
        fclose($file['stream']);
    }

    public function test_cancelled_jobs_and_old_failure_callbacks_are_fenced_before_io(): void
    {
        $command = $this->source('terminals');
        $export = $this->request($command->user_id);
        $job = new GenerateReportExport($export->id, 1, $export->run_token);
        app(ReportExports::class)->cancel($command->user_id, $export->id);

        $job->handle(app(ReportExports::class));
        $job->failed(new RuntimeException('PRIVATE_FAILURE'));

        $this->assertSame('cancelled', $export->fresh()->status);
        $this->assertSame(2, $export->fresh()->generation);
        $this->assertNull($export->fresh()->error_code);
        Storage::disk('report_exports')->assertMissing($export->file_key);
    }

    #[DataProvider('writeRaces')]
    public function test_late_storage_writes_cannot_publish_after_cancel_or_expiry(bool $expire): void
    {
        $command = $this->source('terminals');
        $export = $this->request($command->user_id);
        $disk = Storage::disk('report_exports');
        $proxy = Mockery::mock($disk);
        $proxy->shouldReceive('put')->once()->andReturnUsing(function (string $key, $stream, array $options) use ($disk, $export, $command, $expire): bool {
            if ($expire) {
                $this->travel(25)->hours();
                app(ReportExports::class)->prune(100);
            } else {
                app(ReportExports::class)->cancel($command->user_id, $export->id);
            }

            return $disk->put($key, $stream, $options);
        });
        Storage::shouldReceive('disk')->with('report_exports')->andReturn($proxy);

        $this->runExport($export);

        $this->assertSame($expire ? 'expired' : 'cancelled', $export->fresh()->status);
        $this->assertSame(2, $export->fresh()->generation);
        $this->assertSame($export->file_key, $export->fresh()->file_key);
        $disk->assertMissing($export->file_key);
    }

    public static function writeRaces(): array
    {
        return [[false], [true]];
    }

    public function test_write_errors_are_redacted_and_the_artifact_path_remains_tracked(): void
    {
        $command = $this->source('terminals');
        $export = $this->request($command->user_id);
        $disk = Storage::disk('report_exports');
        $proxy = Mockery::mock($disk);
        $proxy->shouldReceive('put')->once()->andThrow(new RuntimeException('PRIVATE_PATH password=PRIVATE_SECRET'));
        Storage::shouldReceive('disk')->with('report_exports')->andReturn($proxy);

        $this->runExport($export);

        $this->assertSame('failed', $export->fresh()->status);
        $this->assertSame('storage_unavailable', $export->fresh()->error_code);
        $this->assertStringNotContainsString('PRIVATE_', json_encode(app(ReportExports::class)->page($command->user_id), JSON_THROW_ON_ERROR));
        $this->assertSame($export->file_key, $export->fresh()->file_key);
        $disk->assertMissing($export->file_key);
    }

    public function test_pruning_fences_stale_processing_and_rotates_bounded_cleanup_without_deleting_history(): void
    {
        $this->freezeTime();
        $first = ReportExport::factory()->create(['status' => 'processing', 'lease_expires_at' => now()->subSecond()]);
        $second = ReportExport::factory()->create(['status' => 'cancelled']);
        $disk = Storage::disk('report_exports');
        $disk->put($first->file_key, 'first');
        $disk->put($second->file_key, 'second');

        $this->assertSame(['processed' => 1, 'deleted' => 1, 'errors' => 0], app(ReportExports::class)->prune(1));
        $this->assertSame('failed', $first->fresh()->status);
        $this->assertSame('generation_timeout', $first->fresh()->error_code);
        $this->assertSame(2, $first->fresh()->generation);
        $this->assertNotNull($first->fresh()->last_cleanup_at);
        $this->assertNull($second->fresh()->last_cleanup_at);
        $this->assertSame(1, app(ReportExports::class)->prune(1)['processed']);

        $disk->assertMissing($first->file_key);
        $disk->assertMissing($second->file_key);
        $this->assertDatabaseCount('report_exports', 2);
        $this->assertSame($first->request_key, $first->fresh()->request_key);
    }

    public function test_delete_failures_keep_the_path_for_a_later_prune_attempt(): void
    {
        $this->freezeTime();
        $export = ReportExport::factory()->create(['status' => 'cancelled']);
        $manager = Storage::getFacadeRoot();
        $disk = Storage::disk('report_exports');
        $disk->put($export->file_key, 'partial');
        $proxy = Mockery::mock($disk);
        $proxy->shouldReceive('delete')->once()->andReturn(false);
        Storage::shouldReceive('disk')->with('report_exports')->andReturn($proxy);

        $this->assertSame(['processed' => 1, 'deleted' => 0, 'errors' => 1], app(ReportExports::class)->prune(1));

        $this->assertSame($export->file_key, $export->fresh()->file_key);
        Storage::swap($manager);
        $this->assertSame(['processed' => 1, 'deleted' => 1, 'errors' => 0], app(ReportExports::class)->prune(1));
        $disk->assertMissing($export->file_key);
    }

    public function test_prune_command_refuses_invalid_limits_and_reports_cleanup(): void
    {
        ReportExport::factory()->create(['status' => 'cancelled']);
        $this->artisan('report-exports:prune', ['--limit' => '1001'])->assertFailed();
        $this->artisan('report-exports:prune', ['--limit' => '1'])->expectsOutputToContain('Richieste controllate: 1.')->assertSuccessful();
    }

    public function test_rollback_cannot_drop_the_export_ledger_with_its_private_path_history(): void
    {
        ReportExport::factory()->create();
        $migration = require database_path('migrations/2026_12_05_232512_create_report_exports_table.php');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot remove the export ledger');
        $migration->down();
    }

    private function source(string $source): TerminalCommand|CTraderCommand|CopyExecution
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-06T10:00:00Z'));
        if ($source === 'terminals') {
            return TerminalCommand::factory()->create(['status' => 'filled']);
        }
        if ($source === 'ctrader') {
            return CTraderCommand::factory()->create(['status' => 'filled']);
        }
        $owner = User::factory()->create();
        $accounts = [];
        foreach (['master', 'follower'] as $name) {
            $accounts[] = TradingAccount::create(['user_id' => $owner->id, 'name' => $name, 'platform' => 'paper', 'broker' => 'Paper', 'login' => $name]);
        }
        $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $accounts[0]->id, 'follower_account_id' => $accounts[1]->id, 'symbols' => ['EURUSD']]);
        $event = TradeEvent::create(['user_id' => $owner->id, 'master_account_id' => $accounts[0]->id, 'event_id' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', 'paper'), 'position_ref' => 'paper-test', 'kind' => 'open', 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000]);

        return CopyExecution::create(['user_id' => $owner->id, 'trade_event_id' => $event->id, 'copy_rule_id' => $rule->id, 'status' => 'simulated', 'volume_micros' => 100000]);
    }

    private function request(int $userId, string $source = 'terminals'): ReportExport
    {
        $result = app(ReportExports::class)->request($userId, ['source' => $source, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'status' => null], (string) Str::uuid());

        return ReportExport::findOrFail($result['export']['id']);
    }

    private function runExport(ReportExport $export): void
    {
        (new GenerateReportExport($export->id, $export->generation, $export->run_token))->handle(app(ReportExports::class));
    }

    /** @return list<array<string, string|null>> */
    private function csv(string $content): array
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, substr($content, 3));
        rewind($stream);
        $header = fgetcsv($stream, escape: '');
        $rows = [];
        while (($cells = fgetcsv($stream, escape: '')) !== false) {
            $rows[] = array_combine($header, $cells);
        }
        fclose($stream);

        return $rows;
    }

    private function duplicate(TerminalCommand $command, int $count): void
    {
        $attributes = $command->fresh()->getRawOriginal();
        unset($attributes['id']);
        $batch = [];
        for ($index = 0; $index < $count; $index++) {
            $batch[] = [...$attributes, 'command_id' => (string) Str::uuid()];
            if (count($batch) === 200) {
                DB::table('terminal_commands')->insert($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            DB::table('terminal_commands')->insert($batch);
        }
    }
}
