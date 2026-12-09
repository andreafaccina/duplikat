<?php

namespace App\Services;

use App\Jobs\GenerateReportExport;
use App\Models\AuditEntry;
use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ReportExports
{
    public function __construct(private ExecutionReports $reports) {}

    /** @return array{max_rows: int, active_per_user: int, ttl_hours: int} */
    public function limits(): array
    {
        return ['max_rows' => max(1, min(100000, (int) config('reports.max_rows', 100000))),
            'active_per_user' => max(1, min(2, (int) config('reports.active_per_user', 2))), 'ttl_hours' => 24];
    }

    public function storageConfigured(): bool
    {
        return $this->safeDisk(config('reports.export_disk', 'report_exports'));
    }

    /** @return array{data: list<array<string, mixed>>, limits: array<string, int>} */
    public function page(int $userId): array
    {
        return ['data' => ReportExport::where('user_id', $userId)->orderByDesc('id')->limit(20)->get()
            ->map(fn (ReportExport $export): array => $this->dto($export))->all(), 'limits' => $this->limits()];
    }

    /**
     * @param  array{source: string, date_from: string, date_to: string, status: ?string, account_id?: int, rule_id?: int, source_symbol?: string}  $filters
     * @return array{export: array<string, mixed>, replayed: bool}
     */
    public function request(int $userId, array $filters, string $key): array
    {
        $key = strtolower($key);
        $hash = hash('sha256', json_encode($filters, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($userId, $filters, $key, $hash): array {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $existing = ReportExport::where('user_id', $userId)->where('request_key', $key)->first();
            if ($existing) {
                abort_unless(hash_equals($existing->payload_hash, $hash), 409, 'Questa richiesta di esportazione usa già filtri diversi.');

                return ['export' => $this->dto($existing), 'replayed' => true];
            }
            abort_unless($this->storageConfigured(), 503, 'Lo spazio privato delle esportazioni non è disponibile.');
            abort_if(ReportExport::where('user_id', $userId)->whereIn('status', ['pending', 'processing'])->where('expires_at', '>', now())->count()
                >= $this->limits()['active_per_user'], 409, 'Hai già due esportazioni in lavorazione. Attendi o annullane una.');
            $token = (string) Str::uuid();
            $export = ReportExport::create(['user_id' => $userId, 'request_key' => $key, 'payload_hash' => $hash, 'source' => $filters['source'],
                'filters' => $filters, 'watermark' => $this->reports->watermark($filters['source']), 'disk' => config('reports.export_disk', 'report_exports'),
                'file_key' => 'exports/'.Str::uuid().'.csv', 'run_token' => $token, 'expires_at' => now()->addHours(24)]);
            GenerateReportExport::dispatch($export->id, 1, $token)->onConnection('database')->onQueue('exports')->beforeCommit();
            AuditEntry::create(['user_id' => $userId, 'action' => 'report_export.requested', 'context' => ['export_id' => $export->id, 'filters' => $filters]]);

            return ['export' => $this->dto($export), 'replayed' => false];
        }, 3);
    }

    /** @return array<string, mixed> */
    public function cancel(int $userId, int $id): array
    {
        return DB::transaction(function () use ($userId, $id): array {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $export = ReportExport::where('user_id', $userId)->lockForUpdate()->findOrFail($id);
            if ($export->expires_at->lte(now()) || in_array($export->status, ['failed', 'cancelled', 'expired'], true)) {
                return $this->dto($export);
            }
            abort_if($export->status === 'ready', 409, 'Un’esportazione già pronta non può essere annullata.');
            $export->update(['status' => 'cancelled', 'generation' => $export->generation + 1, 'run_token' => null,
                'lease_expires_at' => null, 'completed_at' => now()]);
            AuditEntry::create(['user_id' => $userId, 'action' => 'report_export.cancelled', 'context' => ['export_id' => $id]]);

            return $this->dto($export);
        }, 3);
    }

    public function generate(int $id, int $generation, string $token): void
    {
        $claimed = ReportExport::whereKey($id)->where('generation', $generation)->where('run_token', $token)
            ->where('status', 'pending')->where('expires_at', '>', now())
            ->update(['status' => 'processing', 'started_at' => now(), 'lease_expires_at' => now()->addSeconds(75)]);
        if ($claimed !== 1) {
            return;
        }
        $export = ReportExport::findOrFail($id);
        $output = null;
        try {
            if (! $this->safePath($export)) {
                throw new RuntimeException('storage_unavailable');
            }
            $output = fopen('php://temp/maxmemory:1048576', 'w+b');
            if ($output === false || fwrite($output, "\xEF\xBB\xBF") !== 3) {
                throw new RuntimeException('generation_failed');
            }
            $bytes = 3;
            $rows = 0;
            $this->csv($output, ExecutionReports::Columns, $bytes);
            foreach ($this->reports->chunks($export->user_id, $export->filters, $export->watermark, (int) config('reports.chunk_size', 500)) as $chunk) {
                if (! $this->current($id, $generation, $token)->exists()) {
                    $this->fail($id, $generation, $token, 'generation_timeout');
                    $this->deleteFile($export);

                    return;
                }
                foreach ($chunk as $row) {
                    if ($rows >= $this->limits()['max_rows']) {
                        throw new RuntimeException('row_limit_exceeded');
                    }
                    $this->csv($output, array_map(ExecutionReports::csvCell(...), array_values($row)), $bytes);
                    $rows++;
                }
            }
            if (! $this->current($id, $generation, $token)->exists()) {
                $this->fail($id, $generation, $token, 'generation_timeout');
                $this->deleteFile($export);

                return;
            }
            rewind($output);
            try {
                if (! $this->safePath($export)) {
                    throw new RuntimeException('storage_unavailable');
                }
                $stored = Storage::disk($export->disk)->put($export->file_key, $output, ['visibility' => 'private']);
            } catch (Throwable) {
                throw new RuntimeException('storage_unavailable');
            }
            if (! $stored) {
                throw new RuntimeException('storage_unavailable');
            }
            $published = DB::transaction(function () use ($id, $generation, $token, $rows, $bytes, $export): bool {
                if ($this->current($id, $generation, $token)->update(['status' => 'ready', 'rows' => $rows, 'bytes' => $bytes,
                    'completed_at' => now(), 'lease_expires_at' => null, 'run_token' => null]) !== 1) {
                    return false;
                }
                AuditEntry::create(['user_id' => $export->user_id, 'action' => 'report_export.ready', 'context' => ['export_id' => $id, 'rows' => $rows, 'bytes' => $bytes]]);

                return true;
            }, 3);
            if (! $published) {
                $this->fail($id, $generation, $token, 'generation_timeout');
                $this->deleteFile($export);
            }
        } catch (Throwable $exception) {
            $code = in_array($exception->getMessage(), ['row_limit_exceeded', 'byte_limit_exceeded', 'storage_unavailable'], true)
                ? $exception->getMessage() : 'generation_failed';
            $this->fail($id, $generation, $token, $code);
            $this->deleteFile($export);
        } finally {
            if (is_resource($output)) {
                fclose($output);
            }
        }
    }

    public function fail(int $id, int $generation, string $token, string $code = 'generation_failed'): void
    {
        $code = in_array($code, ['generation_failed', 'generation_timeout', 'row_limit_exceeded', 'byte_limit_exceeded', 'storage_unavailable'], true) ? $code : 'generation_failed';
        DB::transaction(function () use ($id, $generation, $token, $code): void {
            $export = ReportExport::whereKey($id)->where('generation', $generation)->where('run_token', $token)
                ->whereIn('status', ['pending', 'processing'])->where('expires_at', '>', now())->lockForUpdate()->first();
            if (! $export) {
                return;
            }
            $export->update(['status' => 'failed', 'error_code' => $code, 'completed_at' => now(), 'lease_expires_at' => null, 'run_token' => null]);
            AuditEntry::create(['user_id' => $export->user_id, 'action' => 'report_export.failed', 'context' => ['export_id' => $id, 'error_code' => $code]]);
        }, 3);
    }

    /** @return array{stream: resource, filename: string, bytes: int} */
    public function download(int $userId, int $id): array
    {
        $export = ReportExport::where('user_id', $userId)->findOrFail($id);
        abort_if($export->expires_at->lte(now()) || $export->status === 'expired', 410, 'L’esportazione è scaduta. Creane una nuova.');
        abort_unless($export->status === 'ready', 409, 'L’esportazione non è pronta per il download.');
        $stream = null;
        try {
            if (! $this->safePath($export)) {
                throw new RuntimeException('storage_unavailable');
            }
            $stream = Storage::disk($export->disk)->readStream($export->file_key);
            if (! is_resource($stream) || (fstat($stream)['size'] ?? null) !== $export->bytes) {
                throw new RuntimeException('storage_unavailable');
            }
        } catch (Throwable) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            abort(503, 'Il file privato non è disponibile. Riprova o richiedi una nuova esportazione.');
        }

        return ['stream' => $stream, 'filename' => $this->filename($export), 'bytes' => $export->bytes];
    }

    /** @return array{processed: int, deleted: int, errors: int} */
    public function prune(int $limit): array
    {
        $ids = ReportExport::where(function (Builder $eligible): void {
            $eligible->where('expires_at', '<=', now())->orWhereIn('status', ['failed', 'cancelled', 'expired'])
                ->orWhere(fn (Builder $processing) => $processing->where('status', 'processing')->where('lease_expires_at', '<=', now()));
        })->orderBy('last_cleanup_at')->orderBy('id')->limit(max(1, min(1000, $limit)))->pluck('id');
        $result = ['processed' => 0, 'deleted' => 0, 'errors' => 0];
        foreach ($ids as $id) {
            $export = DB::transaction(function () use ($id): ?ReportExport {
                $export = ReportExport::whereKey($id)->lockForUpdate()->first();
                if (! $export) {
                    return null;
                }
                if ($export->expires_at->lte(now()) && $export->status !== 'expired') {
                    $export->forceFill(['status' => 'expired', 'generation' => $export->generation + 1, 'run_token' => null,
                        'lease_expires_at' => null, 'completed_at' => $export->completed_at ?? now()]);
                } elseif ($export->status === 'processing' && $export->lease_expires_at?->lte(now())) {
                    $export->forceFill(['status' => 'failed', 'error_code' => 'generation_timeout', 'generation' => $export->generation + 1,
                        'run_token' => null, 'lease_expires_at' => null, 'completed_at' => now()]);
                } elseif (! in_array($export->status, ['failed', 'cancelled', 'expired'], true)) {
                    return null;
                }
                $export->last_cleanup_at = now();
                $export->save();

                return $export;
            }, 3);
            if ($export) {
                $result['processed']++;
                $result[$this->deleteFile($export) ? 'deleted' : 'errors']++;
            }
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function dto(ReportExport $export): array
    {
        return ['id' => $export->id, 'source' => $export->source, 'filters' => $export->filters,
            'status' => $export->expires_at->lte(now()) ? 'expired' : $export->status, 'rows' => $export->rows, 'bytes' => $export->bytes,
            'created_at' => $export->created_at?->toImmutable()->setTimezone('UTC')->toIso8601String(),
            'completed_at' => $export->completed_at?->setTimezone('UTC')->toIso8601String(),
            'expires_at' => $export->expires_at->setTimezone('UTC')->toIso8601String(), 'error_code' => $export->error_code];
    }

    private function current(int $id, int $generation, string $token): Builder
    {
        return ReportExport::whereKey($id)->where('generation', $generation)->where('run_token', $token)->where('status', 'processing')
            ->where('expires_at', '>', now())->where('lease_expires_at', '>', now());
    }

    /** @param resource $output
     * @param  list<int|string>  $cells
     */
    private function csv($output, array $cells, int &$bytes): void
    {
        $written = fputcsv($output, $cells, ',', '"', '', "\r\n");
        if ($written === false) {
            throw new RuntimeException('generation_failed');
        }
        $bytes += $written;
        if ($bytes > max(1, min(67108864, (int) config('reports.max_bytes', 67108864)))) {
            throw new RuntimeException('byte_limit_exceeded');
        }
    }

    private function deleteFile(ReportExport $export): bool
    {
        try {
            $current = ReportExport::find($export->id);
            if (! $current || ($current->expires_at->isFuture() && ! in_array($current->status, ['failed', 'cancelled', 'expired'], true))) {
                return false;
            }

            return $this->safePath($export)
                && Storage::disk($export->disk)->delete($export->file_key);
        } catch (Throwable) {
            return false;
        }
    }

    private function safeKey(string $key): bool
    {
        return preg_match('/^exports\/[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\.csv$/D', $key) === 1;
    }

    private function safePath(ReportExport $export): bool
    {
        if (! $this->safeDisk($export->disk) || ! $this->safeKey($export->file_key)) {
            return false;
        }
        clearstatcache(true);
        $disk = Storage::disk($export->disk);
        $root = $this->canonicalPath($disk->path(''));
        $public = $this->canonicalPath(public_path());
        $directory = $this->canonicalPath($disk->path('exports'));
        $file = $this->canonicalPath($disk->path($export->file_key));

        return $root !== null && $public !== null && $root !== $public && ! str_starts_with($root, $public.'/')
            && $directory === $root.'/exports' && $file === $directory.'/'.basename($export->file_key);
    }

    private function safeDisk(mixed $name): bool
    {
        if (! is_string($name) || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $name) !== 1) {
            return false;
        }
        $disk = config('filesystems.disks.'.$name);
        if (! is_array($disk) || ($disk['driver'] ?? null) !== 'local' || ($disk['visibility'] ?? null) !== 'private'
            || ($disk['serve'] ?? null) !== false || ($disk['throw'] ?? null) !== true || ! empty($disk['url']) || ! is_string($disk['root'] ?? null)
            || str_contains($disk['root'], "\0")) {
            return false;
        }
        $root = strtolower(str_replace('\\', '/', $disk['root']));
        $public = strtolower(str_replace('\\', '/', public_path()));
        if (str_starts_with($root, '//') || (! str_starts_with($root, '/') && preg_match('/^[a-z]:\//D', $root) !== 1)
            || preg_match('/(?:^|\/)\.\.?(?:\/|$)/D', $root) === 1 || strlen(rtrim($root, '/')) < 4) {
            return false;
        }
        $root = rtrim($root, '/');
        $public = rtrim($public, '/');

        if ($root === $public || str_starts_with($root, $public.'/')) {
            return false;
        }
        $canonical = $this->canonicalPath($disk['root']);
        $canonicalPublic = $this->canonicalPath(public_path());

        return $canonical !== null && $canonicalPublic !== null && $canonical !== $canonicalPublic
            && ! str_starts_with($canonical, $canonicalPublic.'/');
    }

    private function canonicalPath(string $path): ?string
    {
        $tail = [];
        $candidate = $path;
        while (($resolved = realpath($candidate)) === false) {
            $parent = dirname($candidate);
            if ($parent === $candidate) {
                return null;
            }
            array_unshift($tail, basename($candidate));
            $candidate = $parent;
        }

        return strtolower(rtrim(str_replace('\\', '/', $resolved), '/').($tail === [] ? '' : '/'.implode('/', $tail)));
    }

    private function filename(ReportExport $export): string
    {
        $filters = $export->filters;
        if (! in_array($export->source, ['paper', 'terminals', 'ctrader', 'netting'], true)
            || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $filters['date_from'] ?? '') !== 1
            || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $filters['date_to'] ?? '') !== 1) {
            return 'duplikat-report.csv';
        }

        return 'duplikat-'.$export->source.'-'.$filters['date_from'].'-'.$filters['date_to'].'.csv';
    }
}
