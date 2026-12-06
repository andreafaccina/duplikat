<?php

namespace Tests\Feature;

use App\Models\CTraderConnection;
use App\Trading\CTrader\ConnectionLease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CTraderConnectionLeaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_repeated_same_second_renewals_keep_the_valid_lease_when_no_columns_change(): void
    {
        $this->freezeTime();
        config(['ctrader.lease_seconds' => 120, 'ctrader.request_timeout_seconds' => 10]);
        $connection = CTraderConnection::factory()->create();
        $owner = (string) Str::uuid();
        $leases = app(ConnectionLease::class);
        $this->assertTrue($leases->acquire($connection->id, $owner));
        $leases->renew($connection->id, $owner);
        $afterFirstRenewal = $connection->fresh()->getRawOriginal();

        $leases->renew($connection->id, $owner);
        $leases->renew($connection->id, $owner);

        $current = $connection->fresh();
        $this->assertSame($afterFirstRenewal, $current->getRawOriginal());
        $this->assertSame($owner, $current->lease_owner);
        $this->assertSame(now()->addSeconds(120)->toDateTimeString(), $current->lease_expires_at->toDateTimeString());
        $this->assertSame(now()->toDateTimeString(), $current->last_heartbeat_at->toDateTimeString());
    }

    #[DataProvider('unavailableLeases')]
    public function test_an_ineligible_lease_still_refuses_renewal_without_changing_the_connection(string $state): void
    {
        $this->freezeTime();
        $owner = (string) Str::uuid();
        $connection = CTraderConnection::factory()->create([
            'lease_owner' => $state === 'unowned' ? null : ($state === 'different_owner' ? (string) Str::uuid() : $owner),
            'lease_expires_at' => match ($state) {
                'expired' => now()->subSecond(),
                'expiry_boundary' => now(),
                default => now()->addSeconds(120),
            },
            'status' => $state === 'revoked' ? 'revoked' : 'connected',
            'last_heartbeat_at' => now()->subMinute(),
        ]);
        $before = $connection->fresh()->getRawOriginal();

        try {
            app(ConnectionLease::class)->renew($state === 'missing' ? $connection->id + 1 : $connection->id, $owner);
            $this->fail('An ineligible lease must not be renewed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('ctrader_worker_lease_lost', $exception->getMessage());
        }

        $this->assertSame($before, $connection->fresh()->getRawOriginal());
    }

    public static function unavailableLeases(): array
    {
        return [
            'expired' => ['expired'],
            'exact expiry boundary' => ['expiry_boundary'],
            'revoked' => ['revoked'],
            'different owner' => ['different_owner'],
            'no owner' => ['unowned'],
            'missing connection' => ['missing'],
        ];
    }
}
