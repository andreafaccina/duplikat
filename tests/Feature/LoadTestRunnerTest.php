<?php

namespace Tests\Feature;

use App\Jobs\ProcessCopyExecution;
use App\Models\CopyExecution;
use App\Services\LoadTesting\LoadProfile;
use App\Services\LoadTesting\LoadTestGuard;
use App\Services\LoadTesting\LoadTestRun;
use App\Services\LoadTesting\LoadWorkerProcessFactory;
use App\Trading\PaperAdapter;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

class LoadTestRunnerTest extends TestCase
{
    public function test_fake_worker_lifecycle_verifies_queue_fanout_dedupe_quota_and_sanitized_observation_report(): void
    {
        $this->isolatedMemoryDatabase();
        Process::preventStrayProcesses();
        Process::fake(['*' => function () {
            foreach (CopyExecution::where('status', 'pending')->pluck('id') as $id) {
                (new ProcessCopyExecution($id))->handle(app(PaperAdapter::class));
                (new ProcessCopyExecution($id))->handle(app(PaperAdapter::class));
            }
            DB::table('jobs')->delete();

            return Process::describe()->iterations(0)->exitCode(0);
        }]);
        $report = app(LoadTestRun::class)->run(new LoadProfile(users: 2, followers: 2, events: 3, workers: 2));
        $this->assertTrue($report['success']);
        $this->assertSame(12, $report['counts']['simulated']);
        $this->assertSame(24, $report['counts']['queued_jobs_including_duplicates']);
        $this->assertSame(6, $report['counts']['event_replays_confirmed']);
        $this->assertSame(12, $report['quota']['consumed']);
        $this->assertSame(12, $report['observed_latency']['sample_count']);
        $this->assertNotContains(false, $report['invariants']);
        Process::assertRan(fn (PendingProcess $process): bool => $process->command[2] === 'system:load-worker'
            && $process->quietly && $process->environment['DB_DATABASE'] === ':memory:'
            && $process->environment['DB_PASSWORD_FILE'] === '(empty)' && $process->environment['APP_KEY_FILE'] === '(empty)'
            && $process->environment['PAYPAL_SECRET'] === '(empty)' && $process->environment['PAYPAL_SECRET_FILE'] === '(empty)'
            && $process->environment['STRIPE_WEBHOOK_SECRET'] === '(empty)' && $process->environment['STRIPE_WEBHOOK_SECRET_FILE'] === '(empty)'
            && str_starts_with($process->environment['APP_CONFIG_CACHE'], '.codex/load-config-')
            && ! str_contains(implode(' ', $process->command), 'password') && ! str_contains(implode(' ', $process->command), 'DB_PASSWORD'));
        $this->assertStringNotContainsString('DB_PASSWORD', json_encode($report));
        DB::purge('load_fixture');
    }

    public function test_failed_fake_workers_report_unprocessed_jobs_as_errors_instead_of_claiming_throughput_success(): void
    {
        $this->isolatedMemoryDatabase();
        Process::preventStrayProcesses();
        Process::fake(['*' => Process::describe()->iterations(0)->exitCode(1)]);
        $report = app(LoadTestRun::class)->run(new LoadProfile(users: 1, followers: 1, events: 2, workers: 1));
        $this->assertFalse($report['success']);
        $this->assertSame(2, $report['counts']['pending_executions']);
        $this->assertSame(2, $report['counts']['error_executions']);
        $this->assertSame(1.0, $report['counts']['error_rate_fraction']);
        $this->assertFalse($report['invariants']['queue_drained']);
        $this->assertSame(0, $report['observed_latency']['sample_count']);
        DB::purge('load_fixture');
    }

    public function test_process_termination_refuses_a_handle_not_belonging_to_this_test_run(): void
    {
        $process = \Mockery::mock(InvokedProcess::class);
        $process->shouldReceive('command')->once()->andReturn('php artisan ctrader:work 1');
        $this->expectException(RuntimeException::class);
        app(LoadWorkerProcessFactory::class)->stop($process, '00000000-0000-0000-0000-000000000000');
    }

    private function isolatedMemoryDatabase(): void
    {
        config(['database.connections.load_fixture' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::setDefaultConnection('load_fixture');
        $guard = \Mockery::mock(LoadTestGuard::class)->makePartial();
        $guard->shouldReceive('assertEmpty')->once()->andReturn('duplikat_load_fake_process_test');
        $this->app->instance(LoadTestGuard::class,$guard);
        Sleep::fake();
    }
}
