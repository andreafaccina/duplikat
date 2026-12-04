<?php

namespace App\Notifications;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

class VerifyAccountEmail extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 20;

    public CarbonImmutable $expiresAt;

    public function __construct()
    {
        $this->onConnection('database')->onQueue('notifications')->beforeCommit();
        $this->expiresAt = CarbonImmutable::now()->addHour();
    }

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
        return (new MailMessage)
            ->subject('Conferma la tua email Duplikat')
            ->greeting('Conferma il tuo indirizzo email')
            ->line('Conferma questo indirizzo per collegare conti demo e attivare nuovi abbonamenti.')
            ->action('Conferma email', $this->verificationUrl($notifiable))
            ->line('Il link scade entro un’ora. Se non hai creato questo account, ignora il messaggio.');
    }

    public function verificationUrl(User $user): string
    {
        $relative = URL::temporarySignedRoute('verification.verify', $this->expiresAt, ['id' => $user->id, 'hash' => sha1($user->getEmailForVerification())], absolute: false);

        return rtrim((string) config('app.url'), '/').$relative;
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $this->expiresAt->isFuture() && ! $notifiable->hasVerifiedEmail();
    }

    public function backoff(): array
    {
        return [30, 60, 300];
    }
}
