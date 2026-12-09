<?php

namespace App\Console\Commands;

use App\Services\RuntimeHeartbeat;
use App\Services\RuntimeIdentity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class RuntimeHealth extends Command
{
    protected $signature = 'runtime:health {component} {--queue=} {--instance=}';

    protected $description = 'Verifica un heartbeat fresco della specifica istanza locale';

    public function handle(): int
    {
        $component = (string) $this->argument('component');
        $queue = $this->option('queue');
        if (! in_array($component, RuntimeHeartbeat::COMPONENTS, true)
            || ($component === 'queue_worker' ? ! in_array($queue, ['copy', 'notifications', 'exports'], true) : $queue !== null)) {
            return self::INVALID;
        }
        try {
            $instance = $this->option('instance') ?? RuntimeIdentity::name($queue ?? $component);
            if (! is_string($instance) || preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D', $instance) !== 1) {
                return self::INVALID;
            }
            $heartbeat = DB::table('runtime_heartbeats')->useWritePdo()->where('component', $component)->where('instance', $instance)
                ->where('status', 'running')->where('expires_at', '>', now())->first(['details']);
            $valid = $heartbeat !== null && ($queue === null || (json_decode($heartbeat->details ?? '{}', true)['queue'] ?? null) === $queue);

            return $valid ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            return self::FAILURE;
        }
    }
}
