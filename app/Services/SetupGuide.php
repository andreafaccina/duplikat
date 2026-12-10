<?php

namespace App\Services;

use App\Models\CopyRule;
use App\Models\CTraderConnection;
use App\Models\TerminalLink;
use App\Models\TradingAccount;
use App\Models\User;
use App\Trading\TradingEnvironment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SetupGuide
{
    /** @return array<string, mixed> */
    public function forUser(int $userId, string $source, string $environment = 'demo'): array
    {
        abort_unless(in_array($source, ['paper', 'terminals', 'ctrader'], true), 422, 'Scegli un ambiente disponibile.');
        abort_unless(in_array($environment, ['demo', 'live'], true) && ($source !== 'paper' || $environment === 'demo'), 422, 'Scegli un ambiente disponibile.');
        $now = CarbonImmutable::now('UTC');
        $user = User::whereKey($userId)->select('id', 'email_verified_at', 'two_factor_confirmed_at', 'copy_paused', 'admin_copy_paused')
            ->selectRaw('two_factor_secret IS NOT NULL as has_factor_secret')->firstOrFail();
        $connections = $source !== 'paper' ? CTraderConnection::where('user_id', $userId)->where('status', '!=', 'revoked')
            ->where('environment', $environment)
            ->whereNotNull('access_token')->whereNotNull('refresh_token')
            ->orderBy('id')->limit(100)->get(['id', 'status', 'last_heartbeat_at', 'lease_expires_at', 'expires_at'])->keyBy('id') : collect();
        $accounts = $this->accounts($userId, $source, $environment);
        $links = $source !== 'paper' ? $this->terminalLinks($userId, $accounts->where('mode', 'terminal_'.$environment)->modelKeys(), $now) : collect();
        if ($source !== 'paper') {
            $accounts = $accounts->filter(fn (TradingAccount $account): bool => str_starts_with($account->mode, 'ctrader_') ? $connections->has($account->ctrader_connection_id)
                : isset($links[$account->id]) && $links[$account->id]->status !== 'revoked');
        }
        $active = [];
        $onlineMaster = [];
        $onlineFollower = [];
        foreach ($accounts as $account) {
            $active[$account->id] = $account->status === 'active';
            $connection = $connections->get($account->ctrader_connection_id);
            $onlineMaster[$account->id] = app(TradingEnvironment::class)->enabled($environment) && match ($account->mode) {
                'paper' => true,
                'terminal_demo', 'terminal_live' => $links[$account->id]->healthy_snapshot_id !== null
                    && $this->fresh($links[$account->id]->status === 'online', $links[$account->id]->last_seen_at, $links[$account->id]->lease_expires_at, $now),
                'ctrader_demo', 'ctrader_live' => $connection !== null && $connection->expires_at?->greaterThan($now)
                    && $this->fresh($connection->status === 'connected', $connection->last_heartbeat_at, $connection->lease_expires_at, $now),
            };
            $state = str_starts_with($account->mode, 'terminal_') ? json_decode($links[$account->id]->snapshot_state ?? 'null', true) : null;
            if ($environment === 'live' && $state !== null && (($state['demo'] ?? null) !== false || ($state['live_opt_in'] ?? null) !== true)) {
                $onlineMaster[$account->id] = false;
            }
            $onlineFollower[$account->id] = $onlineMaster[$account->id] && (! str_starts_with($account->mode, 'terminal_') || ($state['trade_allowed'] ?? false) === true);
        }
        $rules = CopyRule::where('user_id', $userId)->whereIn('master_account_id', $accounts->modelKeys())
            ->whereIn('follower_account_id', $accounts->modelKeys())->whereColumn('master_account_id', '!=', 'follower_account_id')
            ->orderBy('id')->limit(100)->get(['id', 'master_account_id', 'follower_account_id', 'enabled'])
            ->filter(fn (CopyRule $rule): bool => $this->compatiblePair($accounts[$rule->master_account_id], $accounts[$rule->follower_account_id], $source, $environment));
        $selected = null;
        $best = -1;
        foreach ($rules as $rule) {
            $score = ($rule->enabled ? 4 : 0) + ($active[$rule->master_account_id] && $active[$rule->follower_account_id] ? 2 : 0)
                + ($onlineMaster[$rule->master_account_id] && $onlineFollower[$rule->follower_account_id] ? 1 : 0);
            if ($score > $best) {
                $selected = $rule;
                $best = $score;
            }
        }
        $pair = $selected ? [$selected->master_account_id, $selected->follower_account_id] : [];
        if ($pair === []) {
            $masters = $accounts->sortBy(fn (TradingAccount $account): array => [-((int) $active[$account->id]), -((int) $onlineMaster[$account->id]), $account->id]);
            foreach ($accounts->sortBy(fn (TradingAccount $account): array => [-((int) $active[$account->id]), -((int) $onlineFollower[$account->id]), $account->id]) as $follower) {
                foreach ($masters as $master) {
                    if ($this->compatiblePair($master, $follower, $source, $environment)) {
                        $pair = [$master->id, $follower->id];
                        break 2;
                    }
                }
            }
        }
        $hasPair = count($pair) === 2;
        $enabled = $selected?->enabled === true;
        $steps = [$this->step('email_verified', $user->hasVerifiedEmail() ? 'complete' : 'pending', $source !== 'paper', 'security', 'email_verification_required'),
            $this->step('two_factor', $user->two_factor_confirmed_at !== null && (bool) $user->has_factor_secret ? 'complete' : 'pending', false, 'security', 'two_factor_recommended')];
        if ($source !== 'paper') {
            $connected = $hasPair && $onlineMaster[$pair[0]] && $onlineFollower[$pair[1]];
            $connectionAction = $hasPair && ! $onlineMaster[$pair[0]] ? (str_starts_with($accounts[$pair[0]]->mode, 'ctrader_') ? 'ctrader' : 'terminals') : $source;
            $disabled = ! app(TradingEnvironment::class)->enabled($environment);
            $steps[] = $this->step('connection', $connected ? 'complete' : ($hasPair || $disabled ? 'attention' : 'pending'), true,
                $connectionAction, $disabled ? 'trading_live_disabled' : ($hasPair ? 'connection_unavailable' : 'connection_missing'));
        }
        $steps[] = $this->step('account_pair', $hasPair ? 'complete' : 'pending', true, $source === 'paper' ? 'accounts' : $source, 'account_pair_missing');
        $steps[] = $this->step('enabled_rule', $enabled ? 'complete' : 'pending', true, 'rules', 'enabled_rule_missing');
        $pause = ! $hasPair || ! $enabled ? 'setup_incomplete' : ($user->admin_copy_paused ? 'admin_copy_pause'
            : ($user->copy_paused ? 'global_pause' : (! $active[$pair[0]] || ! $active[$pair[1]] ? 'account_paused' : null)));
        $steps[] = $this->step('copying_enabled', $pause === null ? 'complete' : ($pause === 'setup_incomplete' ? 'pending' : 'attention'), true,
            $pause === 'setup_incomplete' ? 'rules' : 'cockpit', $pause);
        $steps[] = $this->step('first_copy', $this->hasConfirmation($userId, $source, $environment) ? 'complete' : 'pending', true,
            $source === 'paper' ? 'cockpit' : 'monitoring', 'first_copy_missing');
        $required = array_filter($steps, fn (array $step): bool => $step['required']);
        $complete = count(array_filter($required, fn (array $step): bool => $step['status'] === 'complete'));

        return ['generated_at' => $now->toIso8601String(), 'source' => $source, 'environment' => $environment,
            'progress' => ['completed' => $complete, 'total' => count($required), 'state' => $complete === 0 ? 'not_started' : ($complete === count($required) ? 'configured' : 'in_progress')],
            'steps' => $steps];
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, TradingAccount> */
    private function accounts(int $userId, string $source, string $environment): \Illuminate\Database\Eloquent\Collection
    {
        $query = TradingAccount::where('user_id', $userId);
        if ($source === 'paper') {
            $query->where('mode', 'paper')->whereNull('ctrader_connection_id')->whereNull('broker_account_id');
        } else {
            $query->whereIn('account_type', ['HEDGED', 'NETTED'])->where(function (EloquentBuilder $demo) use ($environment): void {
                $demo->where(fn (EloquentBuilder $terminal): EloquentBuilder => $terminal->where('mode', 'terminal_'.$environment)->whereIn('platform', ['mt4', 'mt5'])->whereNull('ctrader_connection_id')->whereNull('broker_account_id'))
                    ->orWhere(fn (EloquentBuilder $ctrader): EloquentBuilder => $ctrader->where('mode', 'ctrader_'.$environment)->where('platform', 'ctrader'));
            });
        }

        return $query->orderBy('id')->limit(100)->get(['id', 'status', 'mode', 'platform', 'ctrader_connection_id', 'account_type'])->keyBy('id');
    }

    private function compatiblePair(TradingAccount $master, TradingAccount $follower, string $source, string $environment): bool
    {
        if ($master->id === $follower->id) {
            return false;
        }
        if ($source === 'paper') {
            return $master->mode === 'paper' && $follower->mode === 'paper';
        }

        return $follower->account_type === 'HEDGED' && $follower->mode === ($source === 'terminals' ? 'terminal_'.$environment : 'ctrader_'.$environment)
            && in_array($master->mode, ['terminal_'.$environment, 'ctrader_'.$environment], true)
            && (! str_starts_with($master->mode, 'ctrader_') || ! str_starts_with($follower->mode, 'ctrader_') || $master->ctrader_connection_id === $follower->ctrader_connection_id);
    }

    /** @param list<int> $accountIds
     * @return Collection<int, TerminalLink>
     */
    private function terminalLinks(int $userId, array $accountIds, CarbonImmutable $now): Collection
    {
        return TerminalLink::join('trading_accounts as account', 'account.id', '=', 'terminal_links.trading_account_id')
            ->leftJoin('terminal_snapshots as snapshot', function (JoinClause $join) use ($now): void {
                $join->on('snapshot.terminal_link_id', '=', 'terminal_links.id')->where('snapshot.continuity_ok', true)
                    ->where('snapshot.observed_at', '>=', $now->subSeconds(30))->where('snapshot.observed_at', '<=', $now)
                    ->where('snapshot.account_state->connected', true);
            })
            ->where('terminal_links.user_id', $userId)->where('account.user_id', $userId)->whereIn('account.id', $accountIds)
            ->whereColumn('account.platform', 'terminal_links.platform')->whereColumn('account.login', 'terminal_links.login')
            ->whereColumn('account.broker', 'terminal_links.server')->orderBy('terminal_links.id')->limit(100)
            ->get(['terminal_links.id', 'terminal_links.trading_account_id', 'terminal_links.status', 'terminal_links.last_seen_at', 'terminal_links.lease_expires_at', 'snapshot.id as healthy_snapshot_id', 'snapshot.account_state as snapshot_state'])
            ->keyBy('trading_account_id');
    }

    private function fresh(bool $connected, ?CarbonImmutable $heartbeat, ?CarbonImmutable $lease, CarbonImmutable $now): bool
    {
        return $connected && $heartbeat !== null && $heartbeat->betweenIncluded($now->subSeconds(30), $now) && $lease?->greaterThan($now);
    }

    /** @return array{key: string, status: string, required: bool, action: string, detail_code?: string} */
    private function step(string $key, string $status, bool $required, string $action, ?string $detail): array
    {
        $step = ['key' => $key, 'status' => $status, 'required' => $required, 'action' => $action];
        if ($status !== 'complete' && $detail !== null) {
            $step['detail_code'] = $detail;
        }

        return $step;
    }

    private function hasConfirmation(int $userId, string $source, string $environment): bool
    {
        $table = match ($source) {
            'paper' => 'copy_executions', 'terminals' => 'terminal_commands', 'ctrader' => 'ctrader_commands'
        };
        $query = DB::table($table.' as ledger')->where('ledger.user_id', $userId)->where('ledger.status', $source === 'paper' ? 'simulated' : 'filled');
        if ($source === 'paper') {
            $query->join('trade_events as event', 'event.id', '=', 'ledger.trade_event_id')->join('copy_rules as rule', 'rule.id', '=', 'ledger.copy_rule_id')
                ->where('event.user_id', $userId)->where('event.kind', 'open')->whereColumn('event.master_account_id', 'rule.master_account_id');
        } else {
            $copyTable = $source === 'terminals' ? 'terminal_copies' : 'ctrader_copies';
            $copyId = $source === 'terminals' ? 'terminal_copy_id' : 'ctrader_copy_id';
            $query->join($copyTable.' as copy', 'copy.id', '=', 'ledger.'.$copyId)->join('copy_rules as rule', 'rule.id', '=', 'copy.copy_rule_id')
                ->where('copy.user_id', $userId)->where('ledger.kind', 'open');
        }
        $query->join('trading_accounts as master', 'master.id', '=', 'rule.master_account_id')
            ->join('trading_accounts as follower', 'follower.id', '=', 'rule.follower_account_id')->where('rule.user_id', $userId)
            ->where('master.user_id', $userId)->where('follower.user_id', $userId)->whereColumn('master.id', '!=', 'follower.id');
        if ($source === 'ctrader') {
            $query->join('ctrader_connections as authorization', 'authorization.id', '=', 'ledger.ctrader_connection_id')
                ->where('authorization.user_id', $userId)->where('authorization.environment', $environment)->where('follower.mode', 'ctrader_'.$environment)->where('follower.platform', 'ctrader')
                ->where('follower.account_type', 'HEDGED')->whereColumn('follower.ctrader_connection_id', 'authorization.id')
                ->where(fn (Builder $pair): Builder => $pair->where('master.mode', '!=', 'ctrader_'.$environment)->orWhereColumn('master.ctrader_connection_id', 'follower.ctrader_connection_id'));
            $this->constrainBrokerMaster($query, $userId, $environment);
        } elseif ($source === 'paper') {
            $query->where('master.mode', 'paper')->where('follower.mode', 'paper');
            $query->whereNull('master.ctrader_connection_id')->whereNull('follower.ctrader_connection_id')->whereNull('master.broker_account_id')->whereNull('follower.broker_account_id');
        } else {
            $query->join('terminal_links as link', 'link.id', '=', 'ledger.terminal_link_id')->where('link.user_id', $userId)
                ->where('follower.mode', 'terminal_'.$environment)->whereIn('follower.platform', ['mt4', 'mt5'])->where('follower.account_type', 'HEDGED')
                ->whereNull('follower.ctrader_connection_id')->whereNull('follower.broker_account_id')
                ->whereColumn('link.trading_account_id', 'follower.id')->whereColumn('link.platform', 'follower.platform')
                ->whereColumn('link.login', 'follower.login')->whereColumn('link.server', 'follower.broker');
            $this->constrainBrokerMaster($query, $userId, $environment);
        }

        return $query->exists();
    }

    private function constrainBrokerMaster(Builder $query, int $userId, string $environment): void
    {
        $query->where(function (Builder $master) use ($userId, $environment): void {
            $master->where(function (Builder $terminal) use ($userId, $environment): void {
                $terminal->where('master.mode', 'terminal_'.$environment)->whereIn('master.platform', ['mt4', 'mt5'])->whereIn('master.account_type', ['HEDGED', 'NETTED'])
                    ->whereNull('master.ctrader_connection_id')->whereNull('master.broker_account_id')
                    ->whereExists(function (Builder $link) use ($userId): void {
                        $link->selectRaw('1')->from('terminal_links as master_link')->where('master_link.user_id', $userId)
                            ->whereColumn('master_link.trading_account_id', 'master.id')->whereColumn('master_link.platform', 'master.platform')
                            ->whereColumn('master_link.login', 'master.login')->whereColumn('master_link.server', 'master.broker');
                    });
            })->orWhere(function (Builder $ctrader) use ($userId, $environment): void {
                $ctrader->where('master.mode', 'ctrader_'.$environment)->where('master.platform', 'ctrader')->whereIn('master.account_type', ['HEDGED', 'NETTED'])
                    ->whereExists(function (Builder $authorization) use ($userId, $environment): void {
                        $authorization->selectRaw('1')->from('ctrader_connections as master_authorization')->where('master_authorization.user_id', $userId)
                            ->where('master_authorization.environment', $environment)
                            ->whereColumn('master_authorization.id', 'master.ctrader_connection_id');
                    });
            });
        });
    }
}
