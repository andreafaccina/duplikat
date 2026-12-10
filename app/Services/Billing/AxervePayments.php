<?php

namespace App\Services\Billing;

use App\Models\AuditEntry;
use App\Models\BillingCheckout;
use App\Models\BillingInvoice;
use App\Models\BillingMandate;
use App\Models\BillingPlan;
use App\Models\BillingRenewal;
use App\Models\BillingSubscription;
use App\Models\BillingWebhookEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class AxervePayments
{
    public const CONSENT_VERSION = 'axerve-monthly-v1';

    public function __construct(private AxerveClient $client, private CheckoutGuard $guard) {}

    public function checkout(int $userId, int $planId, string $requestKey, bool $consentRecurring = false, ?int $consentAmount = null, ?string $consentCurrency = null): string
    {
        abort_unless($this->client->configured(), 503, 'Banca Sella / Axerve non configurata.');
        abort_unless($consentRecurring, 422, 'È necessario autorizzare esplicitamente gli addebiti mensili Axerve.');
        [$checkout, $created] = DB::transaction(function () use ($userId, $planId, $requestKey, $consentAmount, $consentCurrency): array {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $existing = BillingCheckout::where('user_id', $userId)->where('request_key', $requestKey)->first();
            if ($existing) {
                abort_unless($existing->provider === 'bancasella' && $existing->billing_plan_id === $planId, 409, 'Richiesta già utilizzata per un piano o provider diverso.');
                $this->assertConsent($existing->plan_snapshot, $consentAmount, $consentCurrency);

                return [$existing, false];
            }
            $pending = BillingCheckout::where('user_id', $userId)->whereIn('status', ['creating', 'open'])->first();
            if ($pending) {
                abort_unless($pending->provider === 'bancasella' && $pending->billing_plan_id === $planId, 409, 'Un altro pagamento è ancora in preparazione o verifica.');
                $this->assertConsent($pending->plan_snapshot, $consentAmount, $consentCurrency);

                return [$pending, false];
            }
            $this->guard->assertCanCreate($userId);
            $plan = BillingPlan::whereKey($planId)->where('active', true)->where('bancasella_enabled', true)->where('code', '!=', 'free')->firstOrFail();
            abort_unless($plan->monthly_price_cents > 0 && in_array($plan->currency, ['eur', 'usd', 'gbp'], true), 422, 'Piano mensile Axerve non valido.');
            $this->assertConsent($plan->snapshot(), $consentAmount, $consentCurrency);
            $now = now('UTC');
            $checkout = BillingCheckout::create([
                'user_id' => $userId, 'billing_plan_id' => $plan->id, 'provider' => 'bancasella',
                'request_key' => $requestKey, 'checkout_key' => (string) Str::uuid(), 'plan_snapshot' => $plan->snapshot(),
                'status' => 'creating', 'expires_at' => $now->copy()->addHour(), 'axerve_consent_at' => $now,
                'axerve_consent_version' => self::CONSENT_VERSION, 'axerve_agreement_expires_at' => $now->copy()->addYearNoOverflow()->endOfDay(),
            ]);

            return [$checkout, true];
        }, 3);
        if (! $created) {
            if ($checkout->provider_session_id) {
                $this->reconcile($checkout->provider_session_id);
                $checkout->refresh();
            }
            abort_unless($checkout->status === 'open' && $checkout->expires_at?->isFuture() && $checkout->url, 409, 'Pagamento Axerve concluso, scaduto o incerto: verificare la richiesta esistente senza crearne un’altra.');

            return $this->client->hostedUrl($checkout->url);
        }
        $snapshot = $checkout->plan_snapshot;
        $amount = $this->client->amount((int) $snapshot['monthly_price_cents']);
        $origin = $this->origin();
        try {
            $remote = $this->client->request('POST', '/payment/create', [
                'shopLogin' => config('axerve.shop_login'), 'amount' => $amount, 'currency' => strtoupper($snapshot['currency']),
                'shopTransactionID' => $checkout->checkout_key, 'paymentType' => ['CREDITCARD'], 'requestToken' => 'MASKEDPAN',
                'paymentChannel' => ['channelType' => ['LINK'], 'validityPeriod' => ['validityEnd' => ['UTCDateTime' => $checkout->expires_at->utc()->format('Y-m-d\TH:i:s')]]],
                'responseURLs' => ['buyerOK' => $origin.'/?billing=success', 'buyerKO' => $origin.'/?billing=cancelled', 'serverNotificationURL' => $origin.'/api/billing/axerve/callback'],
                'transDetails' => ['type' => '01F', 'authenticationAmount' => $amount,
                    'recurringTransaction' => ['expiry' => (int) CarbonImmutable::parse($checkout->axerve_agreement_expires_at, 'UTC')->format('Ymd'), 'frequency' => 28]],
            ]);
            $paymentId = $this->client->paymentId($remote['paymentID'] ?? null);
            $url = $this->client->hostedUrl($remote['userRedirect']['href'] ?? null);
            DB::transaction(function () use ($checkout, $paymentId, $url): void {
                User::whereKey($checkout->user_id)->lockForUpdate()->firstOrFail();
                $current = BillingCheckout::findOrFail($checkout->id);
                abort_unless($current->status === 'creating', 409, 'La richiesta Axerve è stata modificata.');
                $current->update(['provider_session_id' => $paymentId, 'url' => $url, 'status' => 'open']);
            }, 3);

            return $url;
        } catch (Throwable $exception) {
            DB::transaction(function () use ($checkout): void {
                User::whereKey($checkout->user_id)->lockForUpdate()->firstOrFail();
                BillingCheckout::whereKey($checkout->id)->where('status', 'creating')->update(['error_code' => 'axerve_creation_requires_review']);
            }, 3);
            throw $exception;
        }
    }

    public function reconcile(string $paymentId): void
    {
        $paymentId = $this->client->paymentId($paymentId);
        $checkout = BillingCheckout::where('provider', 'bancasella')->where('provider_session_id', $paymentId)->first();
        $renewal = $checkout ? null : BillingRenewal::where('provider_payment_id', $paymentId)->first();
        abort_unless($checkout || $renewal, 404, 'Pagamento Axerve non trovato.');
        $target = $checkout ?? $renewal;
        $version = DB::transaction(function () use ($target, $checkout): int {
            User::whereKey($target->user_id)->lockForUpdate()->firstOrFail();
            $target->refresh();
            $field = $checkout ? 'axerve_sync_version' : 'sync_version';
            $target->update([$field => (int) $target->$field + 1]);

            return (int) $target->$field;
        }, 3);
        $detail = $this->client->request('GET', '/payment/detail/'.$paymentId);
        $state = $this->outcome($detail, $paymentId, $checkout?->checkout_key ?? $renewal->request_key,
            (int) ($checkout?->plan_snapshot['monthly_price_cents'] ?? $renewal->amount_cents),
            (string) ($checkout?->plan_snapshot['currency'] ?? $renewal->currency));
        DB::transaction(function () use ($checkout, $renewal, $target, $version, $detail, $state, $paymentId): void {
            User::whereKey($target->user_id)->lockForUpdate()->firstOrFail();
            $target->refresh();
            $field = $checkout ? 'axerve_sync_version' : 'sync_version';
            if ((int) $target->$field !== $version) {
                return;
            }
            if ($checkout) {
                $this->finishFirst($checkout, $detail, $state);
            } else {
                $this->finishRenewal($renewal, $state);
            }
            $event = $paymentId.':'.hash('sha256', $state.':'.($detail['transactionState'] ?? '').':'.($detail['transactionErrorCode'] ?? ''));
            BillingWebhookEvent::firstOrCreate(['provider' => 'bancasella', 'provider_event_id' => $event], [
                'type' => 'axerve.payment.'.$state, 'payload_hash' => hash('sha256', $event), 'status' => 'processed', 'stripe_created' => now()->getTimestamp(),
            ]);
        }, 3);
    }

    public function cancel(int $userId): void
    {
        DB::transaction(function () use ($userId): void {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $subscription = BillingSubscription::where('user_id', $userId)->where('provider', 'bancasella')->whereNotIn('status', ['canceled', 'incomplete_expired'])->latest('id')->firstOrFail();
            BillingMandate::where('billing_subscription_id', $subscription->id)->update(['status' => 'cancelled', 'cancelled_at' => now()]);
            $subscription->update(['cancel_at_period_end' => true, 'provider_status' => 'CANCELLED', 'status' => $subscription->paid_until?->isFuture() ? 'active' : 'canceled']);
            AuditEntry::create(['user_id' => $userId, 'action' => 'billing.axerve_renewal_cancelled', 'context' => ['subscription_id' => $subscription->id]]);
        }, 3);
    }

    public function portal(int $userId): string
    {
        abort(422, 'I rinnovi Banca Sella / Axerve si annullano dalla pagina Abbonamento.');
    }

    /** Existing mandates continue after the provider is hidden from new buyers. No uncertain charge is resubmitted. */
    public function renewDue(int $limit = 100): int
    {
        abort_unless($this->client->configured(), 503, 'Ricorrenze Axerve non configurate sul server.');
        $limit = max(1, min(500, $limit));
        foreach (BillingCheckout::where('provider', 'bancasella')->where('status', 'open')->whereNotNull('provider_session_id')->orderBy('updated_at')->orderBy('id')->limit($limit)->get() as $checkout) {
            try {
                $this->reconcile($checkout->provider_session_id);
            } catch (Throwable) {
                DB::transaction(function () use ($checkout): void {
                    User::whereKey($checkout->user_id)->lockForUpdate()->firstOrFail();
                    BillingCheckout::whereKey($checkout->id)->where('status', 'open')->update(['error_code' => 'axerve_first_requires_reconciliation', 'updated_at' => now()]);
                }, 3);
            }
        }
        foreach (BillingRenewal::whereIn('status', ['submitting', 'unknown'])->whereNotNull('provider_payment_id')->orderBy('id')->limit($limit)->get() as $renewal) {
            try {
                $this->reconcile($renewal->provider_payment_id);
            } catch (Throwable) {
                $this->unknown($renewal->id, 'axerve_reconciliation_pending');
            }
        }
        $started = 0;
        foreach (BillingMandate::where('status', 'active')->where('next_charge_at', '<=', now())->orderBy('next_charge_at')->limit($limit)->get() as $candidate) {
            $renewal = DB::transaction(function () use ($candidate): ?BillingRenewal {
                User::whereKey($candidate->user_id)->lockForUpdate()->firstOrFail();
                $mandate = $candidate->fresh();
                $subscription = BillingSubscription::findOrFail($mandate->billing_subscription_id);
                if ($mandate->status !== 'active' || $mandate->next_charge_at->isFuture() || $subscription->cancel_at_period_end || ! in_array($subscription->status, ['active', 'past_due'], true)) {
                    return null;
                }
                if ($mandate->shop_login !== config('axerve.shop_login') || ! $mandate->agreement_expires_at->isFuture() || $mandate->next_charge_at->gte($mandate->agreement_expires_at)) {
                    $mandate->update(['status' => 'expired']);
                    $subscription->update(['cancel_at_period_end' => true, 'provider_status' => 'EXPIRED', 'status' => $subscription->paid_until?->isFuture() ? 'active' : 'canceled']);

                    return null;
                }
                $periodEnd = $this->anniversary($mandate->next_charge_at, $mandate->anchor_day);
                if ($periodEnd->lte(now())) {
                    $mandate->update(['status' => 'needs_review']);
                    $subscription->update(['status' => 'past_due', 'provider_status' => 'BILLING_GAP_REVIEW']);

                    return null;
                }
                $key = $mandate->next_charge_at->format('Y-m');
                $lastPayment = BillingInvoice::where('billing_subscription_id', $subscription->id)->where('provider', 'bancasella')->where('status', 'paid')->latest('paid_at')->first();
                if ($lastPayment?->paid_at?->addDays($mandate->frequency_days)->isFuture()) {
                    return null;
                }
                if (BillingRenewal::where('billing_subscription_id', $subscription->id)->where('period_key', $key)->exists()) {
                    return null;
                }

                return BillingRenewal::create([
                    'user_id' => $mandate->user_id, 'billing_subscription_id' => $subscription->id, 'billing_mandate_id' => $mandate->id,
                    'period_key' => $key, 'request_key' => (string) Str::uuid(), 'amount_cents' => $mandate->amount_cents,
                    'currency' => $mandate->currency, 'status' => 'submitting', 'due_at' => $mandate->next_charge_at, 'period_end' => $periodEnd,
                ]);
            }, 3);
            if (! $renewal) {
                continue;
            }
            $started++;
            try {
                $mandate = BillingMandate::findOrFail($renewal->billing_mandate_id);
                $remote = $this->client->request('POST', '/payment/create', [
                    'shopLogin' => $mandate->shop_login, 'amount' => $this->client->amount($renewal->amount_cents),
                    'currency' => strtoupper($renewal->currency), 'shopTransactionID' => $renewal->request_key,
                    'transDetails' => ['type' => '01N', 'previousTransDetails' => ['paymentID' => $mandate->first_payment_id]],
                ]);
                $paymentId = $this->client->paymentId($remote['paymentID'] ?? null);
                $paymentToken = $remote['paymentToken'] ?? null;
                abort_unless(is_string($paymentToken) && preg_match('/^[A-Za-z0-9_-]{10,256}$/D', $paymentToken), 502, 'Sessione di rinnovo Axerve non valida.');
                $send = DB::transaction(function () use ($renewal, $mandate, $paymentId): bool {
                    User::whereKey($renewal->user_id)->lockForUpdate()->firstOrFail();
                    $current = $renewal->fresh();
                    $currentMandate = $mandate->fresh();
                    $current->update(['provider_payment_id' => $paymentId]);
                    if ($currentMandate->status !== 'active' || ! $currentMandate->agreement_expires_at->isFuture() || $current->charge_started_at !== null) {
                        $current->update(['status' => 'cancelled', 'finished_at' => now(), 'error_code' => 'mandate_stopped_before_submit']);

                        return false;
                    }
                    $current->update(['charge_started_at' => now(), 'sync_version' => (int) $current->sync_version + 1]);

                    return true;
                }, 3);
                if (! $send) {
                    continue;
                }
                $this->client->request('POST', '/payment/submit', ['shopLogin' => $mandate->shop_login, 'paymentType' => 'CREDITCARD',
                    'paymentTypeDetails' => ['creditcard' => ['token' => $mandate->token]]], $paymentToken);
                $this->reconcile($paymentId);
            } catch (Throwable) {
                $this->unknown($renewal->id, 'axerve_renewal_requires_reconciliation');
            }
        }

        return $started;
    }

    private function unknown(int $renewalId, string $reason): void
    {
        $initial = BillingRenewal::findOrFail($renewalId);
        DB::transaction(function () use ($initial, $reason): void {
            User::whereKey($initial->user_id)->lockForUpdate()->firstOrFail();
            $renewal = $initial->fresh();
            if (! in_array($renewal->status, ['paid', 'cancelled', 'failed'], true)) {
                $renewal->update(['status' => 'unknown', 'error_code' => $reason]);
                $mandate = BillingMandate::findOrFail($renewal->billing_mandate_id);
                if ($mandate->status !== 'cancelled') {
                    BillingSubscription::whereKey($renewal->billing_subscription_id)->update(['status' => 'past_due', 'provider_status' => 'PAYMENT_UNKNOWN']);
                }
            }
        }, 3);
    }

    /** @param array<string, mixed> $detail */
    private function outcome(array $detail, string $paymentId, string $order, int $amountCents, string $currency): string
    {
        abort_unless(($detail['paymentID'] ?? null) === $paymentId && ($detail['shopTransactionID'] ?? null) === $order
            && ($detail['currency'] ?? null) === strtoupper($currency), 422, 'Il pagamento Axerve non corrisponde a ordine, importo o valuta.');
        if (isset($detail['shopLogin'])) {
            abort_unless($detail['shopLogin'] === config('axerve.shop_login'), 422, 'Esercente Axerve non corrispondente.');
        }
        $result = $detail['transactionResult'] ?? '';
        $state = $detail['transactionState'] ?? '';
        if (($result === 'DECLINED' && isset($detail['transactionErrorCode']) && (string) $detail['transactionErrorCode'] !== '0') || in_array($state, ['CAN', 'STO'], true)) {
            return 'failed';
        }
        if ($result !== 'APPROVED' || $state !== 'MOV' || (string) ($detail['transactionErrorCode'] ?? '') !== '0') {
            return 'pending';
        }
        $captured = 0;
        $events = $detail['events'] ?? [];
        abort_unless(is_array($events) && count($events) <= 500, 422, 'Eventi Axerve non validi.');
        foreach ($events as $entry) {
            $event = $entry['event'] ?? [];
            if (in_array($event['eventtype'] ?? '', ['MOV', 'STO'], true)) {
                foreach (['eventerrorcode', 'eventErrorCode', 'errorCode'] as $errorField) {
                    abort_if(isset($event[$errorField]) && (string) $event[$errorField] !== '0', 422, 'Evento di acquisizione Axerve non confermato.');
                }
                $captured += ($event['eventtype'] === 'MOV' ? 1 : -1) * $this->client->minorUnits($event['eventamount'] ?? null);
            }
        }
        abort_unless($captured === $amountCents && $captured > 0, 422, 'Importo Axerve acquisito non corrispondente al piano.');

        return 'paid';
    }

    /** The caller holds the owner lock and the outcome has been read from Axerve, not the browser. @param array<string, mixed> $detail */
    private function finishFirst(BillingCheckout $checkout, array $detail, string $state): void
    {
        if ($checkout->status === 'completed') {
            return;
        }
        if ($state !== 'paid') {
            $checkout->update(['status' => $state === 'failed' ? 'failed' : $checkout->status, 'error_code' => $state === 'failed' ? 'axerve_payment_declined' : 'axerve_outcome_pending', 'updated_at' => now()]);

            return;
        }
        abort_unless($checkout->axerve_consent_at && $checkout->axerve_consent_version === self::CONSENT_VERSION && $checkout->axerve_agreement_expires_at
            && CarbonImmutable::parse($checkout->axerve_agreement_expires_at, 'UTC')->isFuture(), 422, 'Consenso ricorrente Axerve non disponibile o scaduto.');
        $token = $detail['token'] ?? $detail['tokenDetails']['TokenValue'] ?? null;
        abort_unless(is_string($token) && preg_match('/^[A-Za-z0-9_-]{6,256}$/D', $token)
            && ($detail['threeDS']['authenticationResult']['authenticationStatus'] ?? null) === 'Y', 422, 'Token Axerve o autenticazione iniziale non verificati.');
        abort_if(BillingSubscription::where('user_id', $checkout->user_id)->whereNotIn('status', ['canceled', 'incomplete_expired'])->exists(), 409, 'Un altro abbonamento è già associato al cliente.');
        $started = CarbonImmutable::now('UTC');
        $until = $this->anniversary($started, $started->day);
        $snapshot = $checkout->plan_snapshot;
        $subscription = BillingSubscription::create([
            'user_id' => $checkout->user_id, 'billing_plan_id' => $checkout->billing_plan_id, 'provider' => 'bancasella',
            'provider_subscription_id' => $checkout->provider_session_id, 'provider_status' => 'ACTIVE', 'status' => 'active',
            'plan_snapshot' => $snapshot, 'paid_until' => $until, 'current_period_end' => $until, 'cancel_at_period_end' => false,
        ]);
        BillingMandate::create([
            'user_id' => $checkout->user_id, 'billing_subscription_id' => $subscription->id, 'first_payment_id' => $checkout->provider_session_id,
            'shop_login' => config('axerve.shop_login'), 'token' => $token, 'status' => 'active',
            'amount_cents' => $snapshot['monthly_price_cents'], 'currency' => $snapshot['currency'], 'anchor_day' => $started->day,
            'frequency_days' => 28, 'consent_at' => $checkout->axerve_consent_at, 'consent_version' => $checkout->axerve_consent_version,
            'agreement_expires_at' => $checkout->axerve_agreement_expires_at, 'next_charge_at' => $until,
        ]);
        $this->invoice($subscription, $checkout->provider_session_id, (int) $snapshot['monthly_price_cents']);
        $checkout->update(['status' => 'completed', 'provider_subscription_id' => $subscription->provider_subscription_id, 'error_code' => null]);
        AuditEntry::create(['user_id' => $checkout->user_id, 'action' => 'billing.axerve_mandate_created', 'context' => ['subscription_id' => $subscription->id, 'consent_version' => self::CONSENT_VERSION]]);
    }

    private function finishRenewal(BillingRenewal $renewal, string $state): void
    {
        if ($renewal->status === 'paid') {
            return;
        }
        $subscription = BillingSubscription::findOrFail($renewal->billing_subscription_id);
        $mandate = BillingMandate::findOrFail($renewal->billing_mandate_id);
        if ($state === 'paid') {
            $this->invoice($subscription, $renewal->provider_payment_id, $renewal->amount_cents);
            $renewal->update(['status' => 'paid', 'finished_at' => now(), 'error_code' => null]);
            $subscription->update(['status' => 'active', 'provider_status' => $mandate->status === 'cancelled' ? 'CANCELLED' : 'ACTIVE',
                'paid_until' => $renewal->period_end, 'current_period_end' => $renewal->period_end, 'cancel_at_period_end' => $mandate->status === 'cancelled']);
            $mandate->update(['next_charge_at' => $renewal->period_end]);
        } elseif ($state === 'failed') {
            $renewal->update(['status' => 'failed', 'finished_at' => now(), 'error_code' => 'axerve_renewal_declined']);
            if ($mandate->status !== 'cancelled') {
                $mandate->update(['status' => 'needs_review']);
                $subscription->update(['status' => 'past_due', 'provider_status' => 'PAYMENT_FAILED']);
            }
        } else {
            $renewal->update(['status' => 'unknown', 'error_code' => 'axerve_outcome_pending']);
            if ($mandate->status !== 'cancelled') {
                $subscription->update(['status' => 'past_due', 'provider_status' => 'PAYMENT_UNKNOWN']);
            }
        }
    }

    private function invoice(BillingSubscription $subscription, string $paymentId, int $amountCents): void
    {
        $existing = BillingInvoice::where('provider', 'bancasella')->where('provider_invoice_id', $paymentId)->first();
        abort_if($existing && ($existing->user_id !== $subscription->user_id || $existing->billing_subscription_id !== $subscription->id), 422, 'Fattura Axerve non corrispondente.');
        $record = BillingInvoice::firstOrCreate(['provider' => 'bancasella', 'provider_invoice_id' => $paymentId], [
            'user_id' => $subscription->user_id, 'billing_subscription_id' => $subscription->id, 'amount_paid' => $amountCents,
            'currency' => $subscription->plan_snapshot['currency'], 'status' => 'paid', 'paid_at' => now(),
        ]);
        app(PaymentReceipts::class)->record($record);
    }

    private function anniversary(CarbonImmutable $date, int $anchorDay): CarbonImmutable
    {
        $month = $date->startOfMonth()->addMonth();

        return $month->day(min($anchorDay, $month->daysInMonth))->setTime($date->hour, $date->minute, $date->second);
    }

    private function origin(): string
    {
        $origin = rtrim((string) config('app.url'), '/');
        $parts = parse_url($origin);
        abort_unless(is_array($parts) && in_array($parts['scheme'] ?? '', ['http', 'https'], true) && isset($parts['host'])
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['query']) && ! isset($parts['fragment']), 503, 'URL pubblico del sito non valido.');

        return $origin;
    }

    /** @param array<string, mixed> $snapshot */
    private function assertConsent(array $snapshot, ?int $amount, ?string $currency): void
    {
        abort_unless($amount === (int) $snapshot['monthly_price_cents'] && $currency === $snapshot['currency'], 409, 'Prezzo del piano modificato: aggiorna la pagina e conferma nuovamente il consenso.');
    }
}
