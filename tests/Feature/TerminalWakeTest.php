<?php

namespace Tests\Feature;

use App\Models\TerminalCommand;
use App\Trading\Terminal\TerminalWake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TerminalWakeTest extends TestCase
{
    use RefreshDatabase;

    public function test_disabled_wake_adds_no_database_or_http_work_to_the_copy_path(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        config(['terminal.gateway_wake_url' => '', 'terminal.gateway_wake_token' => '']);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $this->assertFalse(app(TerminalWake::class)->notifyPending(1));
        $this->assertSame([], $queries);
        Http::assertNothingSent();
    }

    public function test_wake_only_hints_owned_pending_links_and_never_dispatches_their_commands(): void
    {
        $command = TerminalCommand::factory()->create();
        TerminalCommand::factory()->create();
        config(['terminal.gateway_wake_url' => 'https://gateway.internal/internal/wake', 'terminal.gateway_wake_token' => str_repeat('w', 48)]);
        Http::preventStrayRequests();
        Http::fake(['https://gateway.internal/internal/wake' => Http::response('', 204)]);
        $this->assertTrue(app(TerminalWake::class)->notifyPending($command->user_id));
        Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer '.str_repeat('w', 48))
            && $request->data() === ['scope' => hash_hmac('sha256', 'terminal-owner:'.$command->user_id, (string) config('app.key')), 'links' => [$command->terminal_link_id]]);
        Http::assertSentCount(1);
        $this->assertSame('queued', $command->fresh()->status);
        $this->assertDatabaseCount('billing_usage_periods', 0);
    }

    public function test_gateway_failure_keeps_the_durable_command_available_for_heartbeat_recovery(): void
    {
        $command = TerminalCommand::factory()->create();
        config(['terminal.gateway_wake_url' => 'http://127.0.0.1:8090/internal/wake', 'terminal.gateway_wake_token' => str_repeat('w', 48)]);
        Http::preventStrayRequests();
        Http::fake(['http://127.0.0.1:8090/internal/wake' => fn () => throw new ConnectionException('unavailable')]);
        $this->assertFalse(app(TerminalWake::class)->notifyPending($command->user_id));
        $this->assertSame('queued', $command->fresh()->status);
        $this->assertDatabaseCount('billing_usage_periods', 0);
    }

    #[DataProvider('unsafeWakeTargets')]
    public function test_wake_configuration_cannot_send_the_service_secret_to_unsafe_targets(string $url): void
    {
        config(['terminal.gateway_wake_url' => $url, 'terminal.gateway_wake_token' => str_repeat('w', 48)]);
        Http::preventStrayRequests();
        Http::fake();
        $this->assertFalse(app(TerminalWake::class)->notifyPending(1));
        Http::assertNothingSent();
    }

    public static function unsafeWakeTargets(): array
    {
        return [['http://gateway.example/internal/wake'], ['https://user:pass@gateway.example/internal/wake'],
            ['https://gateway.example/internal/wake?token=x'], ['https://gateway.example/redirect']];
    }
}
