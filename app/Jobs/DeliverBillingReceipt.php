<?php

namespace App\Jobs;

use App\Models\BillingReceipt;
use App\Models\User;
use App\Notifications\BillingPaymentReceipt;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class DeliverBillingReceipt implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 20;

    public function __construct(public int $receiptId) {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $receipt = BillingReceipt::find($this->receiptId);
        if (! $receipt) {
            return;
        }
        $recipient = DB::transaction(function () use ($receipt): ?User {
            $user = User::whereKey($receipt->user_id)->lockForUpdate()->firstOrFail();
            $current = $receipt->fresh();
            if ($current->delivery_status !== 'queued') {
                return null;
            }
            if (! $user->hasVerifiedEmail()) {
                $current->update(['delivery_status' => 'unavailable']);

                return null;
            }
            $current->update(['delivery_status' => 'sending', 'delivery_started_at' => now()]);

            return $user;
        }, 3);
        if ($recipient === null) {
            return;
        }
        if (! User::whereKey($recipient->id)->where('email', $recipient->email)->whereNotNull('email_verified_at')->exists()) {
            BillingReceipt::whereKey($receipt->id)->where('delivery_status', 'sending')->update(['delivery_status' => 'unavailable']);

            return;
        }
        try {
            $recipient->notifyNow(new BillingPaymentReceipt($receipt->fresh()));
            BillingReceipt::whereKey($receipt->id)->where('delivery_status', 'sending')->update(['delivery_status' => 'sent', 'sent_at' => now()]);
        } catch (Throwable) {
            BillingReceipt::whereKey($receipt->id)->where('delivery_status', 'sending')->update(['delivery_status' => 'unknown']);
        }
    }
}
