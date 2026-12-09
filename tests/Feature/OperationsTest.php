<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\OperationsSnapshot;
use App\Services\RuntimeHeartbeat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OperationsTest extends TestCase
{
    use RefreshDatabase;

    private function configure(): string
    {
        $token = str_repeat('o', 64);
        config(['operations.token' => $token, 'app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
        Storage::fake('report_exports');
        config(['filesystems.disks.report_exports.root' => Storage::disk('report_exports')->path('')]);

        return $token;
    }

    public function test_operational_endpoints_are_disabled_by_default_and_user_sessions_do_not_grant_access(): void
    {
        config(['operations.token' => '']);
        $this->getJson('/health/ready')->assertNotFound();
        $this->configure();
        $this->actingAs(User::factory()->create())->getJson('/metrics')->assertUnauthorized();
        $this->withToken('incorrect')->getJson('/health/ready')->assertUnauthorized();
    }

    public function test_ready_is_stateless_sanitized_and_does_not_create_sessions_or_domain_records(): void
    {
        $token = $this->configure();
        $before = DB::table('sessions')->count();
        $response = $this->withToken($token)->getJson('/health/ready');
        $this->assertSame('ready', $response->json('status'), $response->getContent());
        $response->assertOk();
        $this->assertSame(['status', 'checked_at', 'checks'], array_keys($response->json()));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($before, DB::table('sessions')->count());
        $this->assertDatabaseCount('audit_entries', 0);
        $this->assertDatabaseCount('jobs', 0);
        $response->assertDontSee($token)->assertDontSee('DB_PASSWORD')->assertDontSee('database.sqlite');
    }

    public function test_missing_schema_returns_not_ready_and_a_failed_scrape_instead_of_fake_zero_metrics(): void
    {
        $token = $this->configure();
        Schema::drop('runtime_heartbeats');
        $this->withToken($token)->getJson('/health/ready')->assertStatus(503)->assertJsonPath('status', 'not_ready');
        $this->withToken($token)->get('/metrics')->assertStatus(503)->assertDontSee('SQLSTATE')->assertDontSee($token);
    }

    public function test_metrics_use_bounded_component_and_queue_labels_without_tenant_identifiers(): void
    {
        $this->freezeTime();
        $token = $this->configure();
        app(RuntimeHeartbeat::class)->record('queue_worker', 'private-node-name', 'running', 90, ['queue' => 'copy']);
        app(RuntimeHeartbeat::class)->record('scheduler', 'expired-private-node', 'running', 1);
        $this->travel(2)->seconds();
        $response = $this->withToken($token)->get('/metrics')->assertOk()->assertSee('duplikat_ready 1', false)
            ->assertSee('duplikat_runtime_instances{component="queue_worker",queue="copy"} 1', false)
            ->assertSee('duplikat_runtime_instances{component="scheduler",queue=""} 0', false);
        $response->assertDontSee('private-node-name')->assertDontSee('user_id')->assertDontSee($token);
        $this->assertStringContainsString('text/plain', $response->headers->get('Content-Type'));
    }

    public function test_only_configured_proxy_addresses_can_supply_forwarded_scheme_and_host(): void
    {
        config(['operations.trusted_proxies' => ['172.30.0.2']]);
        Route::get('/proxy-test', fn (Request $request) => response()->json(['secure' => $request->isSecure(), 'host' => $request->getHost()]));
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'spoofed.example'])
            ->getJson('/proxy-test')->assertOk()->assertJsonPath('secure', false)->assertJsonPath('host', 'localhost');
        $this->withServerVariables(['REMOTE_ADDR' => '172.30.0.2'])->getJson('/proxy-test')->assertOk()->assertJsonPath('secure', true)->assertJsonPath('host', 'spoofed.example');
        config(['operations.trusted_proxies' => ['*']]);
        $this->getJson('http://localhost/proxy-test')->assertOk()->assertJsonPath('secure', false);
    }

    public function test_runtime_privilege_verification_rejects_ddl_global_access_and_role_indirection(): void
    {
        $this->assertTrue(OperationsSnapshot::runtimeGrantsAllowed(['GRANT USAGE ON *.* TO `u`@`%`', 'GRANT SELECT, INSERT, UPDATE, DELETE ON `duplikat`.* TO `u`@`%`'], 'duplikat'));
        foreach (['GRANT ALL PRIVILEGES ON `duplikat`.* TO `u`@`%`', 'GRANT SELECT, INSERT, UPDATE, DELETE, CREATE ON `duplikat`.* TO `u`@`%`',
            'GRANT SELECT, INSERT, UPDATE, DELETE ON *.* TO `u`@`%`', 'GRANT `admin_role`@`%` TO `u`@`%`'] as $grant) {
            $this->assertFalse(OperationsSnapshot::runtimeGrantsAllowed([$grant], 'duplikat'));
        }
    }

    public function test_readiness_checks_the_selected_export_disk_and_rejects_non_shared_production_state(): void
    {
        $token = $this->configure();
        config(['reports.export_disk' => 'missing-private-disk']);
        $this->withToken($token)->getJson('/health/ready')->assertStatus(503);
        config(['reports.export_disk' => 'report_exports', 'app.env' => 'production', 'app.debug' => false,
            'app.url' => 'https://copier.example', 'operations.trusted_proxies' => ['172.30.0.2'],
            'session.secure' => true, 'session.driver' => 'array', 'cache.default' => 'array',
            'queue.default' => 'database', 'queue.connections.database.after_commit' => true]);
        $this->app->instance('env', 'production');
        $result = app(OperationsSnapshot::class)->ready();
        $checks = array_column($result['checks'], 'status', 'name');
        $this->assertSame('failed', $checks['configuration']);
        $this->assertSame('failed', $checks['queue_configuration']);
    }

    public function test_readiness_rejects_invalid_previous_keys_and_cipher_without_disclosing_them(): void
    {
        $token = $this->configure();
        config(['app.previous_keys' => ['private-invalid-previous-key']]);
        $response = $this->withToken($token)->getJson('/health/ready')->assertStatus(503)->assertDontSee('private-invalid-previous-key');
        $this->assertSame('failed', array_column($response->json('checks'), 'status', 'name')['encryption']);
        config(['app.previous_keys' => [], 'app.cipher' => 'unsupported-cipher']);
        $response = $this->withToken($token)->getJson('/health/ready')->assertStatus(503);
        $this->assertSame('failed', array_column($response->json('checks'), 'status', 'name')['encryption']);
    }

    public function test_production_session_gate_requires_http_only_and_lax_or_strict_cookies(): void
    {
        $this->configure();
        $this->app->instance('env', 'production');
        config(['session.http_only' => true, 'session.same_site' => 'lax']);
        $checks = array_column(app(OperationsSnapshot::class)->ready()['checks'], 'status', 'name');
        $this->assertSame('ok', $checks['session_configuration']);
        config(['session.http_only' => false]);
        $checks = array_column(app(OperationsSnapshot::class)->ready()['checks'], 'status', 'name');
        $this->assertSame('failed', $checks['session_configuration']);
        config(['session.http_only' => true, 'session.same_site' => 'none']);
        $checks = array_column(app(OperationsSnapshot::class)->ready()['checks'], 'status', 'name');
        $this->assertSame('failed', $checks['session_configuration']);
    }
}
