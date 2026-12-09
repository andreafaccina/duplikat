<?php

namespace Tests\Feature;

use App\Services\LoadTesting\LoadTestGuard;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class LoadTestGuardTest extends TestCase
{
    #[DataProvider('unsafeConfigurations')]
    public function test_non_isolated_databases_and_environments_are_refused_before_any_setup(string $environment, string $driver, string $database, bool $cached): void
    {
        $this->expectException(RuntimeException::class);
        (new LoadTestGuard)->assertConfiguration($environment, $driver, $database, $cached);
    }

    public static function unsafeConfigurations(): array
    {
        return [['production', 'mysql', 'duplikat_load_case', false], ['testing', 'sqlite', 'duplikat_load_case', false],
            ['testing', 'mysql', 'duplikat_test', false], ['local', 'mysql', 'duplikat_load_', false], ['testing', 'mysql', 'duplikat_load_Case', false],
            ['testing', 'mysql', 'duplikat_load_case;DROP', false], ['testing', 'mysql', 'duplikat_load_case', true]];
    }

    public function test_empty_schema_guard_preserves_existing_tables_in_its_isolated_test_connection(): void
    {
        config(['database.connections.load_guard' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::setDefaultConnection('load_guard');
        $guard = new class extends LoadTestGuard
        {
            public function database(): string
            {
                return 'main';
            }

            protected function acquireSetupLock(string $database): void {}
        };
        DB::statement("ATTACH DATABASE ':memory:' AS other_load");
        Schema::create('other_load.unrelated_existing_data', fn (Blueprint $table) => $table->id());
        $this->assertSame('main', $guard->assertEmpty());
        Schema::create('owned_existing_data', fn (Blueprint $table) => $table->id());
        DB::table('owned_existing_data')->insert(['id' => 1]);
        try {
            $guard->assertEmpty();
            $this->fail('A nonempty schema was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('load_test_schema_must_be_empty', $exception->getMessage());
        }
        $this->assertSame(1, DB::table('owned_existing_data')->count());
        DB::purge('load_guard');
    }

    public function test_cli_refuses_the_current_test_database_and_unsafe_profiles_without_spawning_children(): void
    {
        Process::preventStrayProcesses();
        Process::fake();
        $this->artisan('system:load-test', ['--users' => '21'])->assertExitCode(2);
        $this->artisan('system:load-test')->assertFailed();
        $this->artisan('system:load-worker', ['run' => '00000000-0000-0000-0000-000000000000'])->assertFailed();
        Process::assertNothingRan();
    }
}
