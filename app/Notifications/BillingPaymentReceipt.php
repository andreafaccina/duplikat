<?php

namespace App\Notifications;

use App\Models\BillingReceipt;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BillingPaymentReceipt extends Notification
{
    public function __construct(public BillingReceipt $receipt) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $amount = intdiv($this->receipt->amount_cents, 100).','.str_pad((string) ($this->receipt->amount_cents % 100), 2, '0', STR_PAD_LEFT);

        return (new MailMessage)->subject('Duplikat · Ricevuta di pagamento #'.$this->receipt->id)
            ->greeting('Pagamento registrato')
            ->line('Importo: '.$amount.' '.strtoupper($this->receipt->currency).'.')
            ->line('Provider: '.match ($this->receipt->provider) {
                'stripe' => 'Stripe', 'paypal' => 'PayPal', default => 'Banca Sella / Axerve'
            }.'.')
            ->line('Riferimento del provider: '.$this->receipt->provider_reference.'.')
            ->line('Data del pagamento: '.$this->receipt->paid_at->utc()->format('d/m/Y H:i:s').' UTC.')
            ->line('Questa ricevuta riepiloga un pagamento verificato presso il provider. Non è una fattura fiscale.')
            ->action('Apri il tuo abbonamento', url('/?billing=receipt'));
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['receipt_id' => $this->receipt->id];
    }
}
