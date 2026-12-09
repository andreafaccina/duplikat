<?php

namespace Tests\Feature;

use App\Services\RuntimeHeartbeat;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class RuntimeQueueWorkTest extends TestCase
{
    use RefreshDatabase;

    public function test_worker_executes_real_database_job_and_finishes_its_own_heartbeat(): void
    {
        config(['operations.instance_id' => 'fixture-node']);
        Queue::connection('database')->push(new RuntimeProbeJob, '', 'copy');
        $this->artisan('runtime:queue-work', ['queue' => 'copy', '--once' => true, '--sleep' => '0'])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseHas('cache', ['key' => 'runtime-probe', 'value' => 'done']);
        $row = DB::table('runtime_heartbeats')->sole();
        $this->assertSame('fixture-node:copy', $row->instance);
        $this->assertSame('stopped', $row->status);
        $this->assertEquals(['queue' => 'copy', 'processed' => 1, 'failed' => 0], json_decode($row->details, true));
    }

    public function test_worker_rejects_bad_options_and_unsafe_reservation_window_before_work(): void
    {
        Queue::connection('database')->push(new RuntimeProbeJob, '', 'copy');
        foreach ([['queue' => 'arbitrary'], ['queue' => 'copy', '--timeout' => '61'], ['queue' => 'copy', '--sleep' => '-1'],
            ['queue' => 'copy', '--tries' => '0'], ['queue' => 'copy', '--max-time' => '0']] as $options) {
            $this->artisan('runtime:queue-work', $options)->assertExitCode(2);
        }
        config(['queue.connections.database.retry_after' => 25]);
        $this->artisan('runtime:queue-work', ['queue' => 'copy'])->assertExitCode(2);
        config(['queue.connections.database.retry_after' => 90, 'queue.connections.database.after_commit' => true]);
        $this->artisan('runtime:queue-work', ['queue' => 'copy'])->assertExitCode(2);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('runtime_heartbeats', 0);
    }

    public function test_initial_heartbeat_failure_leaves_jobs_untouched(): void
    {
        $mock = Mockery::mock(RuntimeHeartbeat::class);
        $mock->shouldReceive('record')->once()->andThrow(new \RuntimeException('private connection credential'));
        $this->app->instance(RuntimeHeartbeat::class, $mock);
        Queue::connection('database')->push(new RuntimeProbeJob, '', 'copy');
        $this->artisan('runtime:queue-work', ['queue' => 'copy', '--once' => true])->doesntExpectOutputToContain('private connection credential')->assertFailed();
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_telemetry_failure_after_start_does_not_repeat_or_fail_a_completed_job(): void
    {
        $mock = Mockery::mock(RuntimeHeartbeat::class);
        $mock->shouldReceive('record')->once()->with('queue_worker', Mockery::any(), 'running', 180, Mockery::any())->andReturnNull();
        $mock->shouldReceive('record')->once()->with('queue_worker', Mockery::any(), 'stopped', 1, Mockery::any())->andThrow(new \RuntimeException('private'));
        $this->app->instance(RuntimeHeartbeat::class, $mock);
        Queue::connection('database')->push(new RuntimeProbeJob, '', 'copy');
        $this->artisan('runtime:queue-work', ['queue' => 'copy', '--once' => true, '--sleep' => '0'])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseHas('cache', ['key' => 'runtime-probe', 'value' => 'done']);
    }
}

class RuntimeProbeJob implements ShouldQueue
{
    public function handle(): void
    {
        DB::table('cache')->insert(['key' => 'runtime-probe', 'value' => 'done', 'expiration' => now()->addMinute()->timestamp]);
    }
}
