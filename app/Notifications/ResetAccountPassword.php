<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Password;

class ResetAccountPassword extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 20;

    public function __construct(#[\SensitiveParameter] public string $token)
    {
        $this->onConnection('database')->onQueue('notifications')->beforeCommit();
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
            ->subject('Reimposta la password Duplikat')
            ->greeting('Recupero della password')
            ->line('È stata richiesta una nuova password per il tuo account Duplikat.')
            ->action('Scegli una nuova password', $this->resetUrl($notifiable))
            ->line('Il link scade entro 60 minuti dalla richiesta. La verifica a due fattori, se attiva, resta necessaria per accedere.')
            ->line('Se non hai richiesto la modifica, ignora il messaggio.');
    }

    public function resetUrl(object $notifiable): string
    {
        return rtrim((string) config('app.url'), '/').'/?'.http_build_query(['reset_token' => $this->token, 'email' => $notifiable->getEmailForPasswordReset()], '', '&', PHP_QUERY_RFC3986);
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return Password::broker()->tokenExists($notifiable, $this->token);
    }

    public function backoff(): array
    {
        return [30, 60, 300];
    }
}
