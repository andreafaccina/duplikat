<?php

namespace Tests\Feature;

use App\Jobs\DeliverBillingReceipt;
use App\Models\BillingInvoice;
use App\Models\BillingReceipt;
use App\Models\User;
use App\Notifications\BillingPaymentReceipt;
use App\Services\Billing\PaymentReceipts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class BillingReceiptsTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_payment_creates_one_immutable_receipt_and_one_atomic_notification_outbox(): void
    {
        Queue::fake();
        $invoice = BillingInvoice::factory()->create(['provider' => 'stripe', 'provider_invoice_id' => 'in_verified']);
        $service = app(PaymentReceipts::class);
        DB::transaction(function () use ($service, $invoice): void {
            $service->record($invoice);
            $service->record($invoice);
        });
        $this->assertDatabaseCount('billing_receipts', 1);
        Queue::assertPushed(DeliverBillingReceipt::class, 1);
        $this->actingAs(User::findOrFail($invoice->user_id))->get('/api/v1/billing/receipts/'.BillingReceipt::sole()->id)
            ->assertOk()->assertSee('in_verified')->assertSee('non è una fattura fiscale');
    }

    public function test_receipt_download_is_authenticated_owner_scoped_and_escapes_provider_reference(): void
    {
        $receipt = BillingReceipt::factory()->create(['provider_reference' => '<script>alert(1)</script>']);
        $this->getJson('/api/v1/billing/receipts/'.$receipt->id)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson('/api/v1/billing/receipts/'.$receipt->id)->assertNotFound();
        $this->actingAs(User::findOrFail($receipt->user_id))->get('/api/v1/billing/receipts/'.$receipt->id)
            ->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>', false)->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_unpaid_or_undated_invoice_never_creates_a_receipt(): void
    {
        Queue::fake();
        foreach (['open', 'failed', 'refunded'] as $status) {
            $invoice = BillingInvoice::factory()->create(['provider_invoice_id' => 'in_'.$status, 'status' => $status]);
            $this->assertNull(DB::transaction(fn () => app(PaymentReceipts::class)->record($invoice)));
        }
        $invoice = BillingInvoice::factory()->create(['provider_invoice_id' => 'in_undated', 'paid_at' => null]);
        $this->assertNull(DB::transaction(fn () => app(PaymentReceipts::class)->record($invoice)));
        $this->assertDatabaseCount('billing_receipts', 0);
        Queue::assertNothingPushed();
    }

    public function test_delivery_is_not_replayed_after_a_successful_send_or_uncertain_mail_failure(): void
    {
        Notification::fake();
        $receipt = BillingReceipt::factory()->create();
        $job = new DeliverBillingReceipt($receipt->id);
        $job->handle();
        $job->handle();
        $this->assertSame('sent', $receipt->fresh()->delivery_status);
        Notification::assertSentToTimes(User::findOrFail($receipt->user_id), BillingPaymentReceipt::class, 1);
        $other = BillingReceipt::factory()->create();
        Notification::shouldReceive('sendNow')->once()->andThrow(new RuntimeException('fixture mail uncertainty'));
        (new DeliverBillingReceipt($other->id))->handle();
        (new DeliverBillingReceipt($other->id))->handle();
        $this->assertSame('unknown', $other->fresh()->delivery_status);
    }

    public function test_unverified_recipient_never_receives_transactional_mail(): void
    {
        Notification::fake();
        $owner = User::factory()->unverified()->create();
        $receipt = BillingReceipt::factory()->create(['user_id' => $owner->id]);
        (new DeliverBillingReceipt($receipt->id))->handle();
        $this->assertSame('unavailable', $receipt->fresh()->delivery_status);
        Notification::assertNothingSent();
    }

    public function test_changing_the_verified_recipient_while_a_receipt_is_claimed_never_sends_to_the_new_address(): void
    {
        Notification::fake();
        $receipt = BillingReceipt::factory()->create();
        Event::listen('eloquent.updated: '.BillingReceipt::class, function (BillingReceipt $updated) use ($receipt): void {
            if ($updated->id === $receipt->id && $updated->delivery_status === 'sending') {
                User::whereKey($receipt->user_id)->update(['email' => 'new_unverified@example.test', 'email_verified_at' => null]);
            }
        });
        (new DeliverBillingReceipt($receipt->id))->handle();
        $this->assertSame('unavailable', $receipt->fresh()->delivery_status);
        Notification::assertNothingSent();
    }
}
