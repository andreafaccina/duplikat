<?php

namespace App\Services\LoadTesting;

use InvalidArgumentException;

class LoadProfile
{
    public function __construct(public readonly int $users = 2, public readonly int $followers = 2, public readonly int $events = 20,
        public readonly int $workers = 2, public readonly int $timeout = 60, public readonly int $pollMs = 50,
        public readonly int $replays = 1, public readonly int $duplicateJobs = 1)
    {
        if ($users < 1 || $users > 20 || $followers < 1 || $followers > 10 || $events < 1 || $events > 200 || $workers < 1 || $workers > 8
            || $timeout < 1 || $timeout > 60 || $pollMs < 10 || $pollMs > 1000 || $replays < 0 || $replays > 2 || $duplicateJobs < 0 || $duplicateJobs > 2
            || $users * $followers * $events * (1 + $duplicateJobs) > 10000) {
            throw new InvalidArgumentException('load_test_profile_out_of_bounds');
        }
    }

    public function toArray(): array
    {
        return ['users' => $this->users, 'followers_per_user' => $this->followers, 'events_per_user' => $this->events, 'workers' => $this->workers,
            'timeout_seconds' => $this->timeout, 'poll_interval_ms' => $this->pollMs, 'event_replays' => $this->replays, 'duplicate_jobs_per_execution' => $this->duplicateJobs];
    }
}
