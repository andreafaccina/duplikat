<?php

namespace Tests\Feature;

use App\Jobs\GenerateReportExport;
use App\Models\ReportExport;
use App\Models\User;
use App\Services\ReportExports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ReportExportApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_export_endpoints_require_a_current_session_and_do_not_reveal_foreign_exports(): void
    {
        $export = ReportExport::factory()->create();
        $this->getJson('/api/v1/report-exports')->assertUnauthorized();
        $this->postJson('/api/v1/report-exports', $this->body())->assertUnauthorized();
        $this->getJson('/api/v1/report-exports/'.$export->id.'/download')->assertUnauthorized();
        $this->postJson('/api/v1/report-exports/'.$export->id.'/cancel')->assertUnauthorized();
        $other = User::factory()->create();
        $this->actingAs($other)->getJson('/api/v1/report-exports')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/report-exports/'.$export->id.'/download')->assertNotFound();
        $this->postJson('/api/v1/report-exports/'.$export->id.'/cancel')->assertNotFound();
        $this->actingAs($export->user)->withSession(['auth.version' => 0]);
        $export->user->forceFill(['auth_version' => 1])->save();

        $this->actingAs($export->user->fresh())->getJson('/api/v1/report-exports')->assertUnauthorized();

        $this->assertSame('pending', $export->fresh()->status);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_flat_request_is_idempotent_and_queues_one_encrypted_job_with_one_audit(): void
    {
        $owner = User::factory()->unverified()->create();
        $body = $this->body();
        $response = $this->actingAs($owner)->postJson('/api/v1/report-exports', $body)
            ->assertAccepted()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('replayed', false);

        $this->postJson('/api/v1/report-exports', [...$body, 'idempotency_key' => strtoupper($body['idempotency_key'])])
            ->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('export.id', $response->json('export.id'));
        $this->postJson('/api/v1/report-exports', [...$body, 'status' => 'rejected'])->assertConflict();

        $this->assertDatabaseCount('report_exports', 1);
        $this->assertDatabaseHas('jobs', ['queue' => 'exports']);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('audit_entries', ['user_id' => $owner->id, 'action' => 'report_export.requested']);
        $this->assertDatabaseCount('audit_entries', 1);
        $this->assertSame(['source' => 'paper', 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'status' => null], $response->json('export.filters'));
        $this->assertSame(['id', 'source', 'filters', 'status', 'rows', 'bytes', 'created_at', 'completed_at', 'expires_at', 'error_code'], array_keys($response->json('export')));
    }

    public function test_active_admission_limit_allows_replay_and_cancel_frees_a_slot_without_duplicate_audits(): void
    {
        $owner = User::factory()->create();
        $body = $this->body();
        $id = $this->actingAs($owner)->postJson('/api/v1/report-exports', $body)->assertAccepted()->json('export.id');
        ReportExport::factory()->create(['user_id' => $owner->id]);
        $next = $this->body();
        $this->postJson('/api/v1/report-exports', $next)->assertConflict();
        $this->postJson('/api/v1/report-exports', $body)->assertOk()->assertJsonPath('replayed', true);

        $this->postJson('/api/v1/report-exports/'.$id.'/cancel')->assertOk()->assertJsonPath('export.status', 'cancelled');
        $this->postJson('/api/v1/report-exports/'.$id.'/cancel')->assertOk()->assertJsonPath('export.status', 'cancelled');
        $this->postJson('/api/v1/report-exports', $next)->assertAccepted()->assertJsonPath('replayed', false);

        $this->assertSame(2, ReportExport::findOrFail($id)->generation);
        $this->assertDatabaseCount('report_exports', 3);
        $this->assertDatabaseCount('jobs', 2);
        $this->assertDatabaseCount('audit_entries', 3);
    }

    public function test_list_is_limited_to_twenty_owned_records_and_hides_internal_fields(): void
    {
        $owner = User::factory()->create();
        $exports = ReportExport::factory()->count(21)->create(['user_id' => $owner->id, 'disk' => 'PRIVATE_DISK', 'file_key' => 'PRIVATE_FILE', 'run_token' => 'PRIVATE_TOKEN']);
        ReportExport::factory()->create();

        $response = $this->actingAs($owner)->getJson('/api/v1/report-exports')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(20, 'data');

        $this->assertSame($exports->pluck('id')->reverse()->take(20)->values()->all(), array_column($response->json('data'), 'id'));
        $this->assertSame(['max_rows' => 100000, 'active_per_user' => 2, 'ttl_hours' => 24], $response->json('limits'));
        foreach (['PRIVATE_DISK', 'PRIVATE_FILE', 'PRIVATE_TOKEN', 'file_key', 'payload_hash', 'request_key', 'watermark', 'run_token', 'generation'] as $private) {
            $response->assertDontSee($private);
        }
    }

    #[DataProvider('invalidRequests')]
    public function test_invalid_export_requests_return_422_without_persisting_any_work(array $changes, string $field): void
    {
        $this->actingAs(User::factory()->create());

        $this->postJson('/api/v1/report-exports', [...$this->body(), ...$changes])->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('report_exports', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public static function invalidRequests(): array
    {
        return [
            'missing key' => [['idempotency_key' => null], 'idempotency_key'],
            'invalid key' => [['idempotency_key' => '../../private'], 'idempotency_key'],
            'cursor prohibited' => [['cursor' => 'any-cursor'], 'cursor'],
            'period too long' => [['date_to' => '2027-01-01'], 'date_to'],
            'status from wrong source' => [['status' => 'filled'], 'status'],
        ];
    }

    public function test_clients_cannot_choose_another_owner_or_storage_and_job_metadata(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $id = $this->actingAs($owner)->postJson('/api/v1/report-exports', [...$this->body(), 'user_id' => $other->id,
            'disk' => 'public', 'file_key' => '../../PRIVATE_FILE', 'watermark' => 999999, 'generation' => 900,
            'run_token' => 'PRIVATE_TOKEN', 'rows' => 9999, 'bytes' => 9999])->assertAccepted()->json('export.id');

        $export = ReportExport::findOrFail($id);
        $this->assertSame($owner->id, $export->user_id);
        $this->assertSame('report_exports', $export->disk);
        $this->assertNotSame('../../PRIVATE_FILE', $export->file_key);
        $this->assertNotSame('PRIVATE_TOKEN', $export->run_token);
        $this->assertSame(1, $export->generation);
        $this->assertSame(0, $export->rows);
        $this->assertSame(0, $export->bytes);
    }

    public function test_creation_is_limited_to_five_attempts_per_hour(): void
    {
        $this->actingAs(User::factory()->create());
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/report-exports', [...$this->body(), 'idempotency_key' => null])->assertUnprocessable();
        }

        $this->postJson('/api/v1/report-exports', $this->body())->assertTooManyRequests();

        $this->assertDatabaseCount('report_exports', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_export_request_rolls_back_the_record_job_and_audit_when_enqueue_fails(): void
    {
        $this->actingAs(User::factory()->create());
        $this->withoutExceptionHandling();
        Queue::createPayloadUsing(fn () => throw new RuntimeException('controlled enqueue failure'));
        try {
            $this->postJson('/api/v1/report-exports', $this->body());
            $this->fail('The controlled queue failure should propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('controlled enqueue failure', $exception->getMessage());
        } finally {
            Queue::createPayloadUsing(null);
        }

        $this->assertDatabaseCount('report_exports', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_ready_download_has_private_csv_headers_and_expires_at_the_exact_deadline(): void
    {
        $this->freezeTime();
        Storage::fake('report_exports');
        $owner = User::factory()->create();
        $id = $this->actingAs($owner)->postJson('/api/v1/report-exports', $this->body())->assertAccepted()->json('export.id');
        $this->getJson('/api/v1/report-exports/'.$id.'/download')->assertConflict();
        $export = ReportExport::findOrFail($id);
        (new GenerateReportExport($id, 1, $export->run_token))->handle(app(ReportExports::class));

        $response = $this->getJson('/api/v1/report-exports/'.$id.'/download')->assertOk()
            ->assertDownload('duplikat-paper-2026-12-01-2026-12-31.csv')->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Referrer-Policy', 'no-referrer');

        $this->assertStringStartsWith("\xEF\xBB\xBFid,source,occurred_at,rule_id,action,status,", $response->streamedContent());
        $this->postJson('/api/v1/report-exports/'.$id.'/cancel')->assertConflict();
        $this->travelTo($export->fresh()->expires_at);
        $this->getJson('/api/v1/report-exports/'.$id.'/download')->assertStatus(410);
        $this->getJson('/api/v1/report-exports')->assertOk()->assertJsonPath('data.0.status', 'expired');
        $this->assertSame('ready', $export->fresh()->status);
    }

    public function test_a_missing_ready_file_returns_a_redacted_error(): void
    {
        config(['app.debug' => false]);
        Storage::fake('report_exports');
        $export = ReportExport::factory()->create(['status' => 'ready', 'bytes' => 100]);

        $response = $this->actingAs($export->user)->getJson('/api/v1/report-exports/'.$export->id.'/download')->assertStatus(503);

        $response->assertJsonPath('message', 'Il file privato non è disponibile. Riprova o richiedi una nuova esportazione.');
        $response->assertDontSee($export->file_key)->assertDontSee('storage/app')->assertDontSee('UnableToReadFile');
    }

    public function test_mutations_require_csrf_outside_the_test_bypass(): void
    {
        $export = ReportExport::factory()->create();
        $environment = $this->app->environment();
        $this->app->detectEnvironment(fn (): string => 'local');
        try {
            $this->actingAs($export->user)->postJson('/api/v1/report-exports', $this->body())->assertStatus(419);
            $this->postJson('/api/v1/report-exports/'.$export->id.'/cancel')->assertStatus(419);
        } finally {
            $this->app->detectEnvironment(fn (): string => $environment);
        }

        $this->assertSame('pending', $export->fresh()->status);
        $this->assertDatabaseCount('report_exports', 1);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    private function body(): array
    {
        return ['source' => 'paper', 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'status' => null, 'idempotency_key' => (string) Str::uuid()];
    }
}
