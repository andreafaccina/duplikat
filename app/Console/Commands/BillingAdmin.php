<?php

namespace App\Console\Commands;

use App\Models\AuditEntry;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BillingAdmin extends Command
{
    protected $signature = 'billing:admin {email : Email of an existing user} {--revoke : Remove administrator privileges}';

    protected $description = 'Grant or revoke application administrator privileges for an existing user';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $administrator = ! (bool) $this->option('revoke');
        $found = DB::transaction(function () use ($email, $administrator): bool {
            $user = User::where('email', $email)->lockForUpdate()->first();
            if (! $user) {
                return false;
            }
            $user->is_admin = $administrator;
            $user->save();
            AuditEntry::create(['user_id' => $user->id, 'action' => $administrator ? 'billing.admin_granted' : 'billing.admin_revoked', 'context' => ['source' => 'cli']]);

            return true;
        }, 3);
        if (! $found) {
            $this->error('Utente non trovato. Registrare prima un account esistente.');

            return self::FAILURE;
        }
        $this->info($administrator ? 'Privilegi amministrativi assegnati.' : 'Privilegi amministrativi revocati.');

        return self::SUCCESS;
    }
}
