<?php

namespace Tests\Feature;

use App\Services\RuntimeHeartbeat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RuntimeHeartbeatTest extends TestCase
{
    use RefreshDatabase;

    public function test_pulses_upsert_one_instance_with_bounded_non_sensitive_details_and_expire(): void
    {
        $this->freezeTime();
        $service = app(RuntimeHeartbeat::class);
        $service->record('queue_worker', 'node-1:queue-default', 'running', 45, ['queue' => 'default', 'processed' => 3, 'failed' => 0]);
        $this->travel(10)->seconds();
        $service->record('queue_worker', 'node-1:queue-default', 'running', 45, ['queue' => 'default', 'processed' => 4]);
        $this->assertDatabaseCount('runtime_heartbeats', 1);
        $row = DB::table('runtime_heartbeats')->sole();
        $this->assertSame(['queue' => 'default', 'processed' => 4], json_decode($row->details, true));
        $this->assertTrue(DB::table('runtime_heartbeats')->where('expires_at', '>', now())->exists());
        $this->travel(46)->seconds();
        $this->assertFalse(DB::table('runtime_heartbeats')->where('expires_at', '>', now())->exists());
    }

    public function test_stopped_and_error_instances_are_immediately_unhealthy_and_pruning_is_bounded(): void
    {
        $this->freezeTime();
        $service = app(RuntimeHeartbeat::class);
        $service->record('scheduler', 'stopped', 'stopped');
        $service->record('scheduler', 'error', 'error');
        $this->travel(2)->seconds();
        $service->record('scheduler', 'live', 'running');
        $this->assertSame(1, $service->forgetExpired(0, 1));
        $this->assertDatabaseCount('runtime_heartbeats', 2);
        $this->assertDatabaseHas('runtime_heartbeats', ['instance' => 'live', 'status' => 'running']);
        $this->assertSame(1, $service->forgetExpired(0, 1));
        $this->assertSame(0, $service->forgetExpired(0, 1));
    }

    #[DataProvider('invalidMetadata')]
    public function test_heartbeat_rejects_sensitive_or_unbounded_metadata_before_writing(string $component, string $instance, string $status, int $ttl, array $details): void
    {
        try {
            app(RuntimeHeartbeat::class)->record($component, $instance, $status, $ttl, $details);
            $this->fail('Invalid runtime metadata was accepted.');
        } catch (InvalidArgumentException) {
            $this->assertDatabaseCount('runtime_heartbeats', 0);
        }
    }

    public static function invalidMetadata(): array
    {
        return [['unknown', 'node', 'running', 45, []], ['scheduler', 'name with spaces', 'running', 45, []], ['scheduler', 'node', 'ok', 45, []],
            ['scheduler', 'node', 'running', 0, []], ['scheduler', 'node', 'running', 3601, []],
            ['ctrader_supervisor', 'node', 'running', 45, ['token' => 'secret']], ['ctrader_supervisor', 'node', 'running', 45, ['active' => 1.0]],
            ['ctrader_supervisor', 'node', 'running', 45, ['active' => -1]], ['queue_worker', 'node', 'running', 45, ['queue' => 'default,secret']],
            ['ctrader_supervisor', 'node', 'running', 45, ['active' => ['nested']]]];
    }

    public function test_internal_pulse_command_accepts_a_valid_component_and_refuses_unknown_components(): void
    {
        $this->artisan('runtime:heartbeat', ['component' => 'scheduler', '--instance' => 'scheduler-1', '--ttl' => '90'])->assertSuccessful();
        $this->assertDatabaseHas('runtime_heartbeats', ['component' => 'scheduler', 'instance' => 'scheduler-1', 'status' => 'running']);
        $this->artisan('runtime:heartbeat', ['component' => 'unknown'])->assertFailed();
        $this->artisan('runtime:heartbeat',['component' => 'scheduler', '--ttl' => '0'])->assertExitCode(2);
        $this->assertDatabaseCount('runtime_heartbeats',1);
    }
}
