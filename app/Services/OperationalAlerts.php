<?php

namespace App\Services;

use App\Models\OperationalAlert;
use Carbon\CarbonImmutable;
use Illuminate\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use UnexpectedValueException;

class OperationalAlerts
{
    public function __construct(private MonitoringSnapshot $snapshot) {}

    public function scanUser(int $userId): bool
    {
        if (! config('alerts.enabled')) {
            return false;
        }
        $lock = Cache::lock('operational-alerts:user:'.$userId, 120);
        if (! $lock->get()) {
            return false;
        }
        $expiresAt = CarbonImmutable::now()->addSeconds(120);

        try {
            $snapshot = $this->snapshot->forUser($userId);
            $issues = $this->normalize($snapshot['issues'] ?? null);
            DB::transaction(function () use ($userId, $issues, $lock, $expiresAt): void {
                $alerts = OperationalAlert::where('user_id', $userId)->lockForUpdate()->get()->keyBy('fingerprint');
                $this->assertLease($lock, $expiresAt);
                $now = CarbonImmutable::now();
                foreach ($issues as $fingerprint => $issue) {
                    $alert = $alerts->get($fingerprint);
                    if (! $alert) {
                        $alert = OperationalAlert::create(['user_id' => $userId, 'fingerprint' => $fingerprint,
                            ...$issue, 'status' => 'pending', 'generation' => 1, 'first_seen_at' => $now, 'last_seen_at' => $now]);
                    } else {
                        $changes = [...$issue, 'last_seen_at' => $now];
                        if ($alert->status === 'resolved') {
                            $changes = [...$changes, 'status' => 'pending', 'generation' => $alert->generation + 1, 'first_seen_at' => $now,
                                'activated_at' => null, 'resolved_at' => null, 'read_at' => null, 'email_queued_at' => null];
                        }
                        $alert->update($changes);
                    }
                    $grace = max(0, (int) config('alerts.grace_seconds', 120));
                    if ($alert->status === 'pending' && $alert->first_seen_at->addSeconds($grace)->lessThanOrEqualTo($now)) {
                        $alert->update(['status' => 'active', 'activated_at' => $now]);
                        app(OperationalAlertDelivery::class)->enqueue($alert);
                    }
                }
                foreach ($alerts as $fingerprint => $alert) {
                    if (! isset($issues[$fingerprint]) && in_array($alert->status, ['pending', 'active'], true)) {
                        $alert->update(['status' => 'resolved', 'resolved_at' => $now]);
                    }
                }
                $this->assertLease($lock, $expiresAt);
            }, 3);

            return true;
        } finally {
            $lock->release();
        }
    }

    private function assertLease(Lock $lock, CarbonImmutable $expiresAt): void
    {
        if (! $expiresAt->isFuture() || ! $lock->isOwnedByCurrentProcess()) {
            throw new RuntimeException('Operational alert scan lease expired.');
        }
    }

    /** @return array<string, array{code: string, source: string, entity_id: ?int, severity: string, issue_count: int}> */
    private function normalize(mixed $issues): array
    {
        if (! is_array($issues)) {
            throw new UnexpectedValueException('Operational monitoring snapshot is incomplete.');
        }
        $result = [];
        foreach ($issues as $issue) {
            if (! is_array($issue) || ! is_string($issue['key'] ?? null) || $issue['key'] === '' || strlen($issue['key']) > 191
                || ! is_string($issue['code'] ?? null) || $issue['code'] === '' || strlen($issue['code']) > 80
                || ! in_array($issue['source'] ?? null, ['terminals', 'ctrader', 'activity', 'billing'], true)
                || ! in_array($issue['severity'] ?? null, ['warning', 'critical', 'info'], true)
                || ! is_int($issue['count'] ?? null) || $issue['count'] < 1
                || (($issue['entity_id'] ?? null) !== null && (! is_int($issue['entity_id']) || $issue['entity_id'] < 1))) {
                throw new UnexpectedValueException('Operational monitoring issue is invalid.');
            }
            $result[$issue['key']] = ['code' => $issue['code'], 'source' => $issue['source'], 'entity_id' => $issue['entity_id'] ?? null,
                'severity' => $issue['severity'], 'issue_count' => $issue['count']];
        }

        return $result;
    }
}
