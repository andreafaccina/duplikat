<?php

namespace App\Services;

use App\Models\AuditEntry;
use App\Models\CopyRule;
use App\Models\CTraderConnection;
use App\Models\TerminalLink;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Services\Billing\QuotaAlerts;
use App\Services\Billing\RenewalAlerts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;

class AdminCustomers
{
    private const array IdentityColumns = ['id', 'name', 'email', 'email_verified_at', 'is_admin', 'two_factor_confirmed_at',
        'copy_paused', 'admin_copy_paused', 'admin_copy_pause_version', 'created_at'];

    public function __construct(private Entitlements $entitlements, private QuotaAlerts $quotaAlerts, private RenewalAlerts $renewalAlerts) {}

    /** @return array<string, mixed> */
    public function page(?string $search, ?Cursor $cursor): array
    {
        $query = User::query()->select(self::IdentityColumns)->orderByDesc('id');
        if ($search !== null && $search !== '') {
            $prefix = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';
            $query->where(function (Builder $matches) use ($prefix): void {
                $matches->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$prefix])
                    ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$prefix]);
            });
        }
        $page = $query->cursorPaginate(50, ['*'], 'cursor', $cursor);
        $ids = $page->getCollection()->modelKeys();
        $accounts = TradingAccount::whereIn('user_id', $ids)->selectRaw('user_id, COUNT(*) as aggregate')->groupBy('user_id')->pluck('aggregate', 'user_id');
        $rules = CopyRule::whereIn('user_id', $ids)->where('enabled', true)->selectRaw('user_id, COUNT(*) as aggregate')->groupBy('user_id')->pluck('aggregate', 'user_id');

        return ['q' => $search, 'data' => $page->getCollection()->map(fn (User $user): array => [
            ...$this->identity($user), 'counts' => ['accounts' => (int) $accounts->get($user->id, 0), 'rules_enabled' => (int) $rules->get($user->id, 0)],
        ])->all(), 'next_cursor' => $page->nextCursor()?->encode()];
    }

    /** @return array<string, mixed> */
    public function detail(int $userId): array
    {
        $user = User::whereKey($userId)->firstOrFail(self::IdentityColumns);
        $limits = $this->entitlements->limits($userId);

        return [
            'customer' => $this->identity($user),
            'counts' => [
                'accounts' => TradingAccount::where('user_id', $userId)->count(),
                'rules_enabled' => CopyRule::where('user_id', $userId)->where('enabled', true)->count(),
                'terminal_links' => TerminalLink::where('user_id', $userId)->where('status', '!=', 'revoked')->count(),
                'ctrader_connections' => CTraderConnection::where('user_id', $userId)->where('status', '!=', 'revoked')->count(),
            ],
            'plan' => ['code' => $limits['plan']['code'], 'name' => $limits['plan']['name'], 'max_copy_pairs' => $limits['max_copy_pairs']],
            'quota' => $this->quotaAlerts->forUser($userId)['quota'],
            'renewal' => $this->renewalAlerts->forUser($userId)['renewal'],
        ];
    }

    /** @return array{customer: array<string, mixed>, changed: bool, replayed: bool} */
    public function pause(int $administratorId, int $userId, bool $paused, int $expectedVersion, ?string $reason, mixed $sessionVersion): array
    {
        return DB::transaction(function () use ($administratorId, $userId, $paused, $expectedVersion, $reason, $sessionVersion): array {
            $users = User::whereIn('id', array_unique([$administratorId, $userId]))->orderBy('id')->lockForUpdate()
                ->get([...self::IdentityColumns, 'auth_version'])->keyBy('id');
            $administrator = $users->get($administratorId);
            abort_unless($administrator?->is_admin, 403);
            abort_unless($administrator->hasVerifiedEmail(), 403, 'Conferma il tuo indirizzo email prima di questa operazione.');
            abort_unless(($sessionVersion === null && $administrator->auth_version === 0) || $sessionVersion === $administrator->auth_version,
                401, 'Sessione scaduta. Accedi nuovamente.');
            $user = $users->get($userId);
            abort_if($user === null, 404);
            $version = $user->admin_copy_pause_version;
            if ($version !== $expectedVersion) {
                if ($version === $expectedVersion + 1 && $user->admin_copy_paused === $paused) {
                    return ['customer' => $this->identity($user), 'changed' => false, 'replayed' => true];
                }
                abort(409, 'Lo stato amministrativo è cambiato. Aggiorna il cliente prima di riprovare.');
            }
            if ($user->admin_copy_paused === $paused) {
                return ['customer' => $this->identity($user), 'changed' => false, 'replayed' => false];
            }
            $before = ['admin_copy_paused' => $user->admin_copy_paused, 'admin_copy_pause_version' => $version];
            $user->forceFill(['admin_copy_paused' => $paused, 'admin_copy_pause_version' => $version + 1])->save();
            AuditEntry::create(['user_id' => $user->id, 'action' => 'admin.copy_pause_changed', 'context' => [
                'actor_id' => $administrator->id, 'before' => $before,
                'after' => ['admin_copy_paused' => $paused, 'admin_copy_pause_version' => $user->admin_copy_pause_version], 'reason' => $reason,
            ]]);

            return ['customer' => $this->identity($user), 'changed' => true, 'replayed' => false];
        }, 3);
    }

    /** @return array<string, mixed> */
    private function identity(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email,
            'email_verified' => $user->hasVerifiedEmail(), 'is_admin' => $user->is_admin,
            'mfa_enabled' => $user->two_factor_confirmed_at !== null, 'copy_paused' => $user->copy_paused,
            'admin_copy_paused' => $user->admin_copy_paused, 'admin_copy_pause_version' => $user->admin_copy_pause_version,
            'created_at' => $user->created_at?->toImmutable()->setTimezone('UTC')->toIso8601String()];
    }
}
