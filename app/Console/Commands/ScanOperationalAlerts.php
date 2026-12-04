<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\OperationalAlerts;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('alerts:scan {--limit=100 : Maximum eligible users per run (1-1000)}')]
#[Description('Detect persistent operational issues without submitting or retrying trading commands')]
class ScanOperationalAlerts extends Command
{
    public const string LockKey = 'operational-alerts:scan';

    public const string CursorKey = 'operational-alerts:cursor';

    public function handle(OperationalAlerts $alerts): int
    {
        $option = (string) $this->option('limit');
        if (! preg_match('/^[1-9][0-9]{0,3}$/D', $option) || (int) $option > 1000) {
            $this->error('Il limite deve essere un intero tra 1 e 1000.');

            return self::INVALID;
        }
        if (! config('alerts.enabled')) {
            $this->info('Rilevazione degli avvisi operativi disattivata.');

            return self::SUCCESS;
        }
        $lock = Cache::lock(self::LockKey, 300);
        if (! $lock->get()) {
            $this->info('Una rilevazione degli avvisi è già in corso.');

            return self::SUCCESS;
        }

        try {
            $deadline = hrtime(true) + 45_000_000_000;
            $cursor = max(0, (int) Cache::get(self::CursorKey, 0));
            $owners = $this->candidates()->where('id', '>', $cursor)->orderBy('id')->limit((int) $option)->pluck('id');
            if ($owners->isEmpty() && $cursor > 0) {
                $owners = $this->candidates()->orderBy('id')->limit((int) $option)->pluck('id');
            }
            $count = 0;
            $failed = 0;
            foreach ($owners as $ownerId) {
                if (hrtime(true) >= $deadline || ! $lock->isOwnedByCurrentProcess()) {
                    break;
                }
                try {
                    if ($alerts->scanUser((int) $ownerId)) {
                        $count++;
                    }
                } catch (Throwable $exception) {
                    $failed++;
                    Log::warning('operational_alerts.scan_failed', ['user_id' => (int) $ownerId, 'exception_type' => $exception::class]);
                }
                if (! $lock->isOwnedByCurrentProcess()) {
                    break;
                }
                Cache::forever(self::CursorKey, (int) $ownerId);
            }
            $this->info('Utenti controllati: '.$count.'; errori: '.$failed.'.');

            return $failed === 0 ? self::SUCCESS : self::FAILURE;
        } finally {
            $lock->release();
        }
    }

    /** @return Builder<User> */
    private function candidates(): Builder
    {
        return User::query()->where(function (Builder $query): void {
            $query->orWhereExists(function (QueryBuilder $nested): void {
                $nested->selectRaw('1')->from('billing_renewals')->whereColumn('billing_renewals.user_id', 'users.id')
                    ->whereIn('status', ['unknown', 'submitting'])->where('due_at', '<=', now('UTC'));
            });
            $query->orWhereExists(function (QueryBuilder $nested): void {
                $nested->selectRaw('1')->from('billing_subscriptions as subscription')->whereColumn('subscription.user_id', 'users.id')
                    ->whereNotNull('subscription.paid_until')->whereIn('subscription.provider', ['stripe', 'paypal', 'bancasella'])
                    ->where(function (QueryBuilder $condition): void {
                        $condition->where(function (QueryBuilder $state): void {
                            $state->whereIn('subscription.status', ['past_due', 'unpaid', 'paused'])->where('subscription.cancel_at_period_end', false);
                        })->orWhere(function (QueryBuilder $state): void {
                            $state->where('subscription.provider', 'bancasella')->where('subscription.provider_status', 'EXPIRED');
                        });
                    })->whereNotExists(function (QueryBuilder $newer): void {
                        $newer->selectRaw('1')->from('billing_subscriptions as newer')->whereColumn('newer.user_id', 'subscription.user_id')
                            ->whereColumn('newer.id', '>', 'subscription.id');
                    });
            });
            $query->orWhereExists(function (QueryBuilder $nested): void {
                $nested->selectRaw('1')->from('billing_usage_periods')->whereColumn('billing_usage_periods.user_id', 'users.id')
                    ->where('period_start', now('UTC')->startOfMonth()->toDateString())
                    ->where(function (QueryBuilder $usage): void {
                        $usage->where('consumed_count', '>', 0)->orWhere('reserved_count', '>', 0);
                    });
            });
            foreach (['terminal_links', 'ctrader_connections'] as $table) {
                $query->orWhereExists(function (QueryBuilder $nested) use ($table): void {
                    $nested->selectRaw('1')->from($table)->whereColumn($table.'.user_id', 'users.id')->where($table.'.status', '!=', 'revoked');
                });
            }
            foreach ([
                'copy_executions' => ['pending', 'failed'],
                'terminal_commands' => ['unknown', 'queued', 'dispatched', 'retry_requested'],
                'ctrader_commands' => ['unknown', 'prepared', 'submitting', 'submitted', 'accepted', 'partially_filled', 'retry_requested'],
                'operational_alerts' => ['pending', 'active'],
            ] as $table => $statuses) {
                $query->orWhereExists(function (QueryBuilder $nested) use ($table, $statuses): void {
                    $nested->selectRaw('1')->from($table)->whereColumn($table.'.user_id', 'users.id')->whereIn($table.'.status', $statuses);
                });
            }
        });
    }
}
