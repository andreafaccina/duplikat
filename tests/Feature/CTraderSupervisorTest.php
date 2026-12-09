<?php

namespace Tests\Feature;

use App\Console\Commands\CTraderSupervise;
use App\Models\CTraderConnection;
use App\Services\RuntimeHeartbeat;
use App\Trading\CTrader\CTraderSupervisor;
use App\Trading\CTrader\SupervisorOptions;
use App\Trading\CTrader\WorkerProcessFactory;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

class CTraderSupervisorTest extends TestCase
{
    use RefreshDatabase;

    public function test_concurrency_and_sharding_bound_children_and_never_put_credentials_in_arguments(): void
    {
        Process::preventStrayProcesses();
        Process::fake(['*' => Process::describe()->iterations(10000)]);
        $connections = CTraderConnection::factory()->count(8)->create();
        $factory = new RecordingWorkerProcessFactory;
        $supervisor = new CTraderSupervisor($factory);
        $options = new SupervisorOptions(concurrency: 2, shardCount: 2, shardIndex: 0);
        $snapshot = $supervisor->tick($options, 0);
        $this->assertSame(2, $snapshot['active']);
        $this->assertSame(2, $snapshot['capacity']);
        foreach (array_keys($factory->started) as $id) {
            $this->assertSame(0, $id % 2);
        }
        $supervisor->tick($options, 1);
        $this->assertCount(2, $factory->started);
        Process::assertRan(fn (PendingProcess $process): bool => is_array($process->command) && count($process->command) === 6
            && $process->command[2] === 'ctrader:work' && $process->quietly && $process->timeout === null
            && ! str_contains(implode(' ', $process->command), 'fake-access-token') && ! str_contains(implode(' ', $process->command), 'fake-refresh-token'));
        $supervisor->forceShutdown();
    }

    public function test_active_external_leases_revocations_and_removed_tokens_are_not_launched(): void
    {
        $this->freezeTime();
        Process::preventStrayProcesses();
        Process::fake(['*' => Process::describe()->iterations(10000)]);
        CTraderConnection::factory()->revoked()->create();
        CTraderConnection::factory()->create(['lease_owner' => 'another-worker', 'lease_expires_at' => now()->addMinute()]);
        CTraderConnection::factory()->create(['access_token' => null]);
        $expired = CTraderConnection::factory()->create(['lease_owner' => 'old-worker', 'lease_expires_at' => now()->subSecond()]);
        $factory = new RecordingWorkerProcessFactory;
        $supervisor = new CTraderSupervisor($factory);
        $supervisor->tick(new SupervisorOptions, 0);
        $this->assertSame([$expired->id], array_keys($factory->started));
        $supervisor->forceShutdown();
    }

    public function test_own_children_survive_discovery_lease_exclusion_and_revocation_stops_only_that_child(): void
    {
        $this->freezeTime();
        Process::preventStrayProcesses();
        Process::fake(['*' => Process::describe()->iterations(10000)]);
        $first = CTraderConnection::factory()->create();
        $second = CTraderConnection::factory()->create();
        $factory = new RecordingWorkerProcessFactory;
        $supervisor = new CTraderSupervisor($factory);
        $options = new SupervisorOptions(concurrency: 2, stopGraceSeconds: 5);
        $supervisor->tick($options, 0);
        $first->update(['lease_owner' => 'actual-child-lease', 'lease_expires_at' => now()->addMinute()]);
        $this->assertSame(2, $supervisor->tick($options, 1)['active']);
        $this->assertCount(0, $factory->requestedStops);
        $second->update(['status' => 'revoked']);
        $supervisor->tick($options, 2);
        $this->assertCount(1, $factory->requestedStops);
        $supervisor->tick($options, 7);
        $this->assertCount(1, $factory->forcedStops);
        $this->assertSame(1, $supervisor->statistics($options, 7)['active']);
        $supervisor->forceShutdown();
        $this->assertSame('actual-child-lease', $first->fresh()->lease_owner);
    }

    public function test_crashes_back_off_exponentially_without_respawning_early_and_stable_lifetime_resets_backoff(): void
    {
        Process::preventStrayProcesses();
        Process::fake(['*' => Process::describe()->iterations(10000)->exitCode(1)]);
        $connection = CTraderConnection::factory()->create();
        $factory = new RecordingWorkerProcessFactory;
        $supervisor = new CTraderSupervisor($factory);
        $options = new SupervisorOptions(concurrency: 1, restartBackoffSeconds: 2, restartMaxBackoffSeconds: 20, stableSeconds: 60);
        $supervisor->tick($options, 0);
        $factory->started[$connection->id]->stop(0);
        $this->assertSame(1, $supervisor->tick($options, 1)['backoff']);
        $this->assertSame(0, $supervisor->tick($options, 2)['active']);
        $this->assertSame(1, $supervisor->tick($options, 4)['active']);
        $factory->started[$connection->id]->stop(0);
        $supervisor->tick($options, 5);
        $this->assertSame(0, $supervisor->tick($options, 8)['active']);
        $this->assertSame(1, $supervisor->tick($options, 10)['active']);
        $factory->started[$connection->id]->stop(0);
        $supervisor->tick($options, 100);
        $this->assertSame(1, $supervisor->tick($options, 103)['active']);
        $this->assertSame(4, $factory->launches);
        $supervisor->forceShutdown();
    }

    public function test_shutdown_signals_every_child_then_uses_one_common_forced_deadline(): void
    {
        Process::preventStrayProcesses();
        Process::fake(['*' => Process::describe()->iterations(10000)]);
        CTraderConnection::factory()->count(3)->create();
        $factory = new RecordingWorkerProcessFactory;
        $supervisor = new CTraderSupervisor($factory);
        $options = new SupervisorOptions(concurrency: 3);
        $supervisor->tick($options, 0);
        $supervisor->requestShutdown(20, 1);
        $this->assertCount(3, $factory->requestedStops);
        $this->assertFalse($supervisor->drain(20));
        $this->assertCount(0, $factory->forcedStops);
        $this->assertTrue($supervisor->drain(21));
        $this->assertCount(3, $factory->forcedStops);
        $supervisor->tick($options, 22);
        $this->assertSame(3, $factory->launches);
    }

    public function test_finite_supervisor_command_records_lifecycle_without_starting_real_processes(): void
    {
        config(['ctrader.client_id' => 'fake-app', 'ctrader.client_secret' => 'secret-not-for-output', 'ctrader.redirect_uri' => 'https://duplikat.test/callback']);
        CTraderConnection::factory()->create();
        Process::preventStrayProcesses();
        Process::fake(['*' => Process::describe()->iterations(10000)->errorOutput('secret-not-for-output')]);
        Sleep::fake();
        app(Kernel::class)->registerCommand(new ClockedCTraderSupervisorCommand);
        $this->artisan('ctrader:supervise', ['--max-runtime' => '3', '--concurrency' => '1'])->doesntExpectOutputToContain('secret-not-for-output')->assertSuccessful();
        $this->assertDatabaseHas('runtime_heartbeats', ['component' => 'ctrader_supervisor', 'status' => 'stopped']);
        $this->assertDatabaseCount('runtime_heartbeats', 1);
        Process::assertRanTimes(fn (PendingProcess $process): bool => $process->command[2] === 'ctrader:work', 1);
    }

    public function test_invalid_shards_or_missing_application_configuration_never_spawn_workers(): void
    {
        Process::preventStrayProcesses();
        Process::fake();
        $this->artisan('ctrader:supervise', ['--shard-count' => '2', '--shard-index' => '2'])->assertExitCode(2);
        $this->artisan('ctrader:supervise', ['--concurrency' => '0'])->assertExitCode(2);
        config(['ctrader.client_id' => '', 'ctrader.client_secret' => '', 'ctrader.redirect_uri' => '']);
        $this->artisan('ctrader:supervise')->assertFailed();
        Process::assertNothingRan();
    }

    public function test_discovery_pages_are_bounded_and_new_capacity_does_not_decrypt_tokens(): void
    {
        Process::preventStrayProcesses();
        Process::fake(['*' => Process::describe()->iterations(10000)]);
        $connections = CTraderConnection::factory()->count(5)->create();
        DB::table('ctrader_connections')->where('id', $connections->last()->id)->update(['access_token' => 'invalid-ciphertext-must-not-be-read']);
        $factory = new RecordingWorkerProcessFactory;
        $supervisor = new CTraderSupervisor($factory);
        $options = new SupervisorOptions(concurrency: 5, discoveryLimit: 2);
        $this->assertSame(2, $supervisor->tick($options, 0)['active']);
        $this->assertSame(4, $supervisor->tick($options, 1)['active']);
        $this->assertSame(5, $supervisor->tick($options, 2)['active']);
        $this->assertSame($connections->pluck('id')->all(), array_keys($factory->started));
        $supervisor->forceShutdown();
    }

    public function test_replica_discovery_obeys_the_child_lease_and_never_releases_it_after_a_crash(): void
    {
        $this->freezeTime();
        Process::preventStrayProcesses();
        Process::fake(['*' => Process::describe()->iterations(10000)]);
        $connection = CTraderConnection::factory()->create();
        $firstFactory = new RecordingWorkerProcessFactory;
        $first = new CTraderSupervisor($firstFactory);
        $secondFactory = new RecordingWorkerProcessFactory;
        $second = new CTraderSupervisor($secondFactory);
        $options = new SupervisorOptions(concurrency: 1);
        $first->tick($options, 0);
        $connection->update(['lease_owner' => 'existing-worker-fence', 'lease_expires_at' => now()->addMinute()]);
        $this->assertSame(0, $second->tick($options, 1)['active']);
        $firstFactory->started[$connection->id]->stop(0);
        $this->assertSame(0, $first->tick($options, 2)['active']);
        $this->assertSame(0, $first->tick($options, 20)['active']);
        $this->assertSame('existing-worker-fence', $connection->fresh()->lease_owner);
        $this->travel(61)->seconds();
        $this->assertSame(1, $second->tick($options, 61)['active']);
        $second->forceShutdown();
    }

    public function test_child_launch_failures_enter_backoff_without_exposing_exception_text(): void
    {
        Process::preventStrayProcesses();
        Process::fake();
        CTraderConnection::factory()->create();
        $factory = new class extends WorkerProcessFactory
        {
            public int $calls = 0;

            public function start(int $connectionId): InvokedProcess
            {
                $this->calls++;
                throw new RuntimeException('DO_NOT_LOG_CREDENTIAL');
            }
        };
        $supervisor = new CTraderSupervisor($factory);
        $options = new SupervisorOptions;
        $this->assertSame(1, $supervisor->tick($options, 0)['backoff']);
        $supervisor->tick($options, 1);
        $this->assertSame(1, $factory->calls);
        $this->assertStringNotContainsString('DO_NOT_LOG_CREDENTIAL', json_encode($supervisor->statistics($options, 1)));
        Process::assertNothingRan();
    }

    public function test_backend_heartbeat_failure_still_stops_children_and_hides_exception_details(): void
    {
        config(['ctrader.client_id' => 'fake-app', 'ctrader.client_secret' => 'fake-secret', 'ctrader.redirect_uri' => 'https://duplikat.test/callback']);
        CTraderConnection::factory()->create();
        Process::preventStrayProcesses();
        Process::fake(['*' => Process::describe()->iterations(10000)]);
        Sleep::fake();
        $factory = new RecordingWorkerProcessFactory;
        $this->app->instance(WorkerProcessFactory::class, $factory);
        $calls = 0;
        $this->mock(RuntimeHeartbeat::class)->shouldReceive('record')->andReturnUsing(function () use (&$calls): void {
            if (++$calls === 2) {
                throw new RuntimeException('DO_NOT_EXPOSE_BACKEND_SECRET');
            }
        });
        app(Kernel::class)->registerCommand(new ClockedCTraderSupervisorCommand);
        $this->artisan('ctrader:supervise', ['--max-runtime' => '3'])->doesntExpectOutputToContain('DO_NOT_EXPOSE_BACKEND_SECRET')->assertFailed();
        $this->assertSame(1, $factory->launches);
        $this->assertCount(1, $factory->requestedStops);
        $this->assertCount(1, $factory->forcedStops);
    }

    public function test_force_stop_failure_does_not_skip_other_children_or_report_the_failed_child_as_stopped(): void
    {
        Process::preventStrayProcesses();
        Process::fake(['*' => Process::describe()->iterations(10000)]);
        CTraderConnection::factory()->count(3)->create();
        $factory = new class extends RecordingWorkerProcessFactory
        {
            public ?InvokedProcess $blocked = null;

            public int $attempts = 0;

            public function forceStop(InvokedProcess $process): void
            {
                $this->attempts++;
                if ($process === $this->blocked) {
                    throw new RuntimeException('Cannot stop fake child.');
                }
                parent::forceStop($process);
            }
        };
        $supervisor = new CTraderSupervisor($factory);
        $options = new SupervisorOptions(concurrency: 3);
        $supervisor->tick($options, 0);
        $factory->blocked = reset($factory->started);
        try {
            $supervisor->forceShutdown();
            $this->fail('A failed forced stop was hidden.');
        } catch (RuntimeException $exception) {
            $this->assertSame('ctrader_supervisor_stop_failed', $exception->getMessage());
        }
        $this->assertSame(3, $factory->attempts);
        $this->assertSame(1, $supervisor->statistics($options, 1)['active']);
        $factory->blocked = null;
        $supervisor->forceShutdown();
    }
}

class RecordingWorkerProcessFactory extends WorkerProcessFactory
{
    public array $started = [];

    public array $requestedStops = [];

    public array $forcedStops = [];

    public int $launches = 0;

    public function start(int $connectionId): InvokedProcess
    {
        $this->launches++;

        return $this->started[$connectionId] = parent::start($connectionId);
    }

    public function requestStop(InvokedProcess $process): void
    {
        $this->requestedStops[] = $process;
        parent::requestStop($process);
    }

    public function forceStop(InvokedProcess $process): void
    {
        $this->forcedStops[] = $process;
        parent::forceStop($process);
    }
}

class ClockedCTraderSupervisorCommand extends CTraderSupervise
{
    private float $seconds = 0;

    protected function monotonicTime(): float
    {
        return ++$this->seconds;
    }
}
