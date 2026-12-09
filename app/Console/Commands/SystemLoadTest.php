<?php

namespace App\Console\Commands;

use App\Services\LoadTesting\LoadProfile;
use App\Services\LoadTesting\LoadTestRun;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Throwable;

class SystemLoadTest extends Command
{
    protected $signature = 'system:load-test {--users=2} {--followers=2} {--events=20} {--workers=2} {--timeout=60} {--poll-ms=50} {--replays=1} {--duplicate-jobs=1}';

    protected $description = 'Misura il percorso paper con coda database e worker reali esclusivamente su uno schema MySQL vuoto duplikat_load_*';

    public function handle(LoadTestRun $runner): int
    {
        try {
            $profile = new LoadProfile($this->number('users'), $this->number('followers'), $this->number('events'), $this->number('workers'),
                $this->number('timeout'), $this->number('poll-ms'), $this->number('replays'), $this->number('duplicate-jobs'));
        } catch (InvalidArgumentException) {
            $this->error('Profilo fuori limite: users<=20, followers<=10, events<=200, workers<=8, timeout<=60 e massimo 10000 job.');

            return self::INVALID;
        }
        try {
            $report = $runner->run($profile);
            File::ensureDirectoryExists(base_path('.codex'));
            File::put(base_path('.codex/load-report.json'), json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $this->line(json_encode($report, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return $report['success'] ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $this->error('Load test rifiutato o interrotto: richiede APP_ENV local/testing, MySQL duplikat_load_* vuoto e configurazione non in cache. Nessuno schema esistente viene cancellato.');

            return self::FAILURE;
        }
    }

    private function number(string $name): int
    {
        $value = $this->option($name);
        if (! is_string($value) || preg_match('/^(0|[1-9][0-9]{0,5})$/D', $value) !== 1) {
            throw new InvalidArgumentException('load_test_invalid_integer');
        }

        return (int) $value;
    }
}
