<?php

namespace App\Jobs;

use App\Services\ReportExports;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class GenerateReportExport implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public function __construct(public int $exportId, public int $generation, public string $token) {}

    /**
     * Execute the job.
     */
    public function handle(ReportExports $exports): void
    {
        $exports->generate($this->exportId, $this->generation, $this->token);
    }

    public function failed(?Throwable $exception): void
    {
        app(ReportExports::class)->fail($this->exportId, $this->generation, $this->token);
    }
}
