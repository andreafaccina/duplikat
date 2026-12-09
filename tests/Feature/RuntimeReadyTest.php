<?php

namespace Tests\Feature;

use App\Services\OperationsSnapshot;
use App\Services\RuntimeHeartbeat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class RuntimeReadyTest extends TestCase
{
    use RefreshDatabase;

    public function test_readiness_command_has_real_exit_codes_and_sanitizes_dependency_exceptions(): void
    {
        $snapshot = Mockery::mock(OperationsSnapshot::class);
        $snapshot->shouldReceive('ready')->once()->andReturn(['status' => 'ready']);
        $snapshot->shouldReceive('ready')->once()->andReturn(['status' => 'not_ready']);
        $snapshot->shouldReceive('ready')->once()->andThrow(new \RuntimeException('private DSN'));
        $this->app->instance(OperationsSnapshot::class, $snapshot);
        $this->artisan('runtime:ready')->assertSuccessful();
        $this->artisan('runtime:ready')->assertFailed();
        $this->artisan('runtime:ready')->doesntExpectOutputToContain('private DSN')->assertFailed();
    }

    public function test_health_requires_the_local_instance_and_correct_queue_and_expires(): void
    {
        $this->freezeTime();
        config(['operations.instance_id' => 'node-1']);
        $heartbeats = app(RuntimeHeartbeat::class);
        $heartbeats->record('queue_worker', 'node-2:copy', 'running', 45, ['queue' => 'copy']);
        $this->artisan('runtime:health', ['component' => 'queue_worker', '--queue' => 'copy'])->assertFailed();
        $heartbeats->record('queue_worker', 'node-1:copy', 'running', 45, ['queue' => 'exports']);
        $this->artisan('runtime:health', ['component' => 'queue_worker', '--queue' => 'copy'])->assertFailed();
        $heartbeats->record('queue_worker', 'node-1:copy', 'running', 45, ['queue' => 'copy']);
        $this->artisan('runtime:health', ['component' => 'queue_worker', '--queue' => 'copy'])->assertSuccessful();
        $this->travel(46)->seconds();
        $this->artisan('runtime:health', ['component' => 'queue_worker', '--queue' => 'copy'])->assertFailed();
        $this->artisan('runtime:health', ['component' => 'scheduler', '--queue' => 'copy'])->assertExitCode(2);
    }

    public function test_scheduler_pulse_uses_container_identity_and_pruning_preserves_live_rows(): void
    {
        $this->freezeTime();
        config(['operations.instance_id' => 'scheduler-node']);
        $this->artisan('runtime:heartbeat', ['component' => 'scheduler', '--ttl' => '180'])->assertSuccessful();
        $this->artisan('runtime:health', ['component' => 'scheduler'])->assertSuccessful();
        app(RuntimeHeartbeat::class)->record('scheduler', 'old-node', 'stopped');
        $this->travel(1)->seconds();
        $this->artisan('runtime:prune', ['--retention' => '0', '--limit' => '1'])->assertSuccessful();
        $this->assertSame(['scheduler-node:scheduler'], DB::table('runtime_heartbeats')->pluck('instance')->all());
        $this->artisan('runtime:prune', ['--limit' => '5001'])->assertExitCode(2);
    }
}
