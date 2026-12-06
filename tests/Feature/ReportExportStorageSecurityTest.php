<?php

namespace Tests\Feature;

use App\Jobs\GenerateReportExport;
use App\Models\ReportExport;
use App\Models\User;
use App\Services\ReportExports;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReportExportStorageSecurityTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $sandboxRoots = [];

    /** @var list<string> */
    private array $links = [];

    private ?string $originalPublicPath = null;

    #[DataProvider('unsafeDisks')]
    public function test_unsafe_storage_configuration_refuses_admission_without_creating_export_work(string $setting, mixed $value): void
    {
        [$name] = $this->sandbox();
        config(['filesystems.disks.'.$name.'.'.$setting => $value, 'app.debug' => false]);

        $this->actingAs(User::factory()->create())->postJson('/api/v1/report-exports', $this->body())
            ->assertStatus(503)->assertJsonPath('message', 'Lo spazio privato delle esportazioni non è disponibile.');

        $this->assertDatabaseCount('report_exports', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public static function unsafeDisks(): array
    {
        return ['public_visibility' => ['visibility', 'public'], 'public_serving' => ['serve', true],
            'silent_write_failures' => ['throw', false], 'public_url' => ['url', 'https://files.example.test'],
            'unsupported_remote_driver' => ['driver', 's3'], 'relative_root' => ['root', 'relative/private'],
            'parent_traversal_root' => ['root', '/tmp/../public']];
    }

    #[DataProvider('publicRootKinds')]
    public function test_a_root_inside_the_public_directory_cannot_be_used_for_private_exports(bool $nested): void
    {
        [$name, $disk] = $this->sandbox();
        config(['filesystems.disks.'.$name.'.root' => $disk->path('_public'.($nested ? '/nested' : ''))]);

        $this->assertFalse(app(ReportExports::class)->storageConfigured());
        $this->actingAs(User::factory()->create())->postJson('/api/v1/report-exports', $this->body())->assertStatus(503);

        $this->assertDatabaseCount('report_exports', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertFileDoesNotExist($disk->path('_public/exports'));
    }

    public static function publicRootKinds(): array
    {
        return ['public_root' => [false], 'public_descendant' => [true]];
    }

    public function test_a_symlinked_disk_root_cannot_hide_a_public_storage_destination(): void
    {
        [$name, $disk] = $this->sandbox();
        $linkedRoot = $disk->path('linked-root');
        $this->link($disk->path('_public'), $linkedRoot);
        config(['filesystems.disks.'.$name.'.root' => $linkedRoot]);

        $this->assertFalse(app(ReportExports::class)->storageConfigured());
        $this->actingAs(User::factory()->create())->postJson('/api/v1/report-exports', $this->body())->assertStatus(503);

        $this->assertFileDoesNotExist($disk->path('_public/exports'));
        $this->assertDatabaseCount('report_exports', 0);
    }

    public function test_an_exports_directory_symlink_cannot_write_or_prune_files_outside_its_private_root(): void
    {
        [$name, $disk] = $this->sandbox();
        $this->link($disk->path('_public'), $disk->path('exports'));
        $export = ReportExport::factory()->create(['disk' => $name]);
        $foreign = $disk->path('_public/'.basename($export->file_key));
        file_put_contents($foreign, 'DO_NOT_REPLACE_OR_DELETE');

        (new GenerateReportExport($export->id, 1, $export->run_token))->handle(app(ReportExports::class));

        $this->assertSame('failed', $export->fresh()->status);
        $this->assertSame('storage_unavailable', $export->fresh()->error_code);
        $this->assertSame('DO_NOT_REPLACE_OR_DELETE', file_get_contents($foreign));
        $result = app(ReportExports::class)->prune(10);
        $this->assertSame(1, $result['errors']);
        $this->assertSame(0, $result['deleted']);
        $this->assertSame('DO_NOT_REPLACE_OR_DELETE', file_get_contents($foreign));
    }

    public function test_an_export_file_symlink_is_blocked_for_generation_download_and_cleanup(): void
    {
        [$name, $disk] = $this->sandbox();
        $disk->makeDirectory('exports');
        $export = ReportExport::factory()->create(['disk' => $name]);
        $foreign = $disk->path('_public/sentinel.csv');
        file_put_contents($foreign, 'PRIVATE_FILE_SENTINEL');
        $this->link($foreign, $disk->path($export->file_key));

        (new GenerateReportExport($export->id, 1, $export->run_token))->handle(app(ReportExports::class));

        $this->assertSame('failed', $export->fresh()->status);
        $this->assertSame('storage_unavailable', $export->fresh()->error_code);
        $this->assertSame('PRIVATE_FILE_SENTINEL', file_get_contents($foreign));
        $export->update(['status' => 'ready', 'bytes' => strlen('PRIVATE_FILE_SENTINEL')]);
        $this->actingAs($export->user)->getJson('/api/v1/report-exports/'.$export->id.'/download')->assertStatus(503)
            ->assertDontSee('PRIVATE_FILE_SENTINEL');
        $export->update(['status' => 'cancelled']);
        $this->assertSame(1, app(ReportExports::class)->prune(10)['errors']);
        $this->assertSame('PRIVATE_FILE_SENTINEL', file_get_contents($foreign));
        $this->assertTrue(is_link($disk->path($export->file_key)));
    }

    public function test_a_resolved_public_adapter_cannot_bypass_private_configuration_during_runtime_io(): void
    {
        [$name, $disk] = $this->sandbox();
        $export = ReportExport::factory()->create(['disk' => $name]);
        (new GenerateReportExport($export->id, 1, $export->run_token))->handle(app(ReportExports::class));
        $disk->assertExists($export->file_key);
        $private = $disk->get($export->file_key);
        $public = Storage::build(['driver' => 'local', 'root' => $disk->path('_public'), 'visibility' => 'private', 'serve' => false, 'throw' => true]);
        Storage::set($name, $public);
        $public->put($export->file_key, str_repeat('P', strlen($private)));

        $this->actingAs($export->user)->getJson('/api/v1/report-exports/'.$export->id.'/download')->assertStatus(503);
        $export->refresh()->update(['status' => 'cancelled']);
        $this->assertSame(1, app(ReportExports::class)->prune(10)['errors']);
        $pending = ReportExport::factory()->create(['disk' => $name]);
        (new GenerateReportExport($pending->id, 1, $pending->run_token))->handle(app(ReportExports::class));

        $this->assertSame('failed', $pending->fresh()->status);
        $this->assertSame('storage_unavailable', $pending->fresh()->error_code);
        $this->assertSame($private, $disk->get($export->file_key));
        $this->assertSame(str_repeat('P', strlen($private)), $public->get($export->file_key));
        $public->assertMissing($pending->file_key);
    }

    public function test_a_private_local_export_is_written_outside_public_and_downloaded_only_after_publication(): void
    {
        [$name, $disk] = $this->sandbox();
        $export = ReportExport::factory()->create(['disk' => $name]);
        $this->actingAs($export->user)->getJson('/api/v1/report-exports/'.$export->id.'/download')->assertConflict();

        (new GenerateReportExport($export->id, 1, $export->run_token))->handle(app(ReportExports::class));

        $disk->assertExists($export->file_key);
        $this->assertSame('ready', $export->fresh()->status);
        $this->assertFileDoesNotExist($disk->path('_public/'.$export->file_key));
        $response = $this->getJson('/api/v1/report-exports/'.$export->id.'/download')->assertOk()->assertDownload()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame($disk->get($export->file_key), $response->streamedContent());
    }

    /** @return array{string, LocalFilesystemAdapter} */
    private function sandbox(): array
    {
        $this->freezeTime();
        $name = 'report_export_security_'.strtolower(Str::random(12));
        $root = storage_path('framework/testing/disks/'.$name);
        config(['reports.export_disk' => $name, 'filesystems.disks.'.$name => [
            'driver' => 'local', 'root' => $root, 'visibility' => 'private', 'serve' => false, 'throw' => true, 'report' => false,
        ], 'app.debug' => false]);
        $disk = Storage::fake($name);
        $this->sandboxRoots[] = $root;
        $this->originalPublicPath ??= public_path();
        File::makeDirectory($disk->path('_public'), 0755, true);
        $this->app->usePublicPath($disk->path('_public'));

        return [$name, $disk];
    }

    private function link(string $target, string $link): void
    {
        if (! function_exists('symlink') || ! @symlink($target, $link)) {
            $this->markTestSkipped('This platform cannot create the symbolic link required by this storage boundary case.');
        }
        $this->links[] = $link;
    }

    private function body(): array
    {
        return ['source' => 'paper', 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'status' => null, 'idempotency_key' => (string) Str::uuid()];
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->links) as $link) {
            if (is_link($link)) {
                @unlink($link);
                if (is_link($link)) {
                    @rmdir($link);
                }
            }
        }
        $base = realpath(storage_path('framework/testing/disks'));
        foreach ($this->sandboxRoots as $root) {
            $resolved = realpath($root);
            if ($base !== false && $resolved !== false && str_starts_with($resolved, $base.DIRECTORY_SEPARATOR)) {
                File::deleteDirectory($resolved);
            }
        }
        if ($this->originalPublicPath !== null) {
            $this->app->usePublicPath($this->originalPublicPath);
        }

        parent::tearDown();
    }
}
