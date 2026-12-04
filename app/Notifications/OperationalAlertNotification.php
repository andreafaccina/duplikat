<?php

namespace App\Notifications;

use App\Models\OperationalAlert;
use App\Models\User;
use App\Services\OperationalAlertDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OperationalAlertNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 20;

    public CarbonImmutable $expiresAt;

    public function __construct(public int $alertId, public int $generation)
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

    public function shouldSend(object $notifiable, string $channel): bool
    {
        $recipient = User::find($notifiable->getKey());
        $alert = OperationalAlert::find($this->alertId);

        return $recipient !== null && $alert !== null && $alert->generation === $this->generation && $this->expiresAt->isFuture()
            && app(OperationalAlertDelivery::class)->eligible($recipient, $alert);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $alert = OperationalAlert::findOrFail($this->alertId);
        $description = match ($alert->code) {
            'connection_waiting' => 'Un collegamento è in attesa di attivazione.',
            'connection_offline' => 'Un collegamento non ha un heartbeat recente o una sessione attiva.',
            'connection_error' => 'Un connettore richiede una verifica.',
            'terminal_snapshot_missing' => 'I dati di un terminale non sono disponibili.',
            'terminal_continuity_lost' => 'La continuità dello storico di un terminale richiede una verifica.',
            'terminal_trading_disabled' => 'Il trading è disabilitato in un terminale.',
            'terminal_broker_disconnected' => 'Un terminale segnala che il broker è scollegato.',
            'terminal_uncertain_commands', 'ctrader_uncertain_commands' => 'Sono presenti comandi con esito da riconciliare.',
            'terminal_pending_stale', 'ctrader_pending_stale', 'paper_pending_stale' => 'Sono presenti operazioni in attesa prolungata.',
            'paper_failed' => 'Un’elaborazione paper è stata interrotta dopo l’esaurimento dei tentativi.',
            'billing_quota_near_limit' => 'La quota mensile di aperture copiate è vicina al limite. Include anche le aperture ancora prenotate.',
            'billing_quota_exhausted' => 'La quota mensile di aperture copiate è stata raggiunta o interamente prenotata. Le nuove aperture richiedono quota disponibile; chiusure e protezioni delle posizioni esistenti restano consentite.',
            'billing_renewal_attention' => 'Il rinnovo dell’abbonamento richiede una verifica. Controlla lo stato del pagamento nella pagina Abbonamento.',
            'billing_renewal_uncertain' => 'Un rinnovo Banca Sella ha esito incerto. Attendi la verifica del pagamento esistente prima di effettuare un nuovo acquisto.',
            'billing_renewal_authorization_required' => 'L’autorizzazione al rinnovo Banca Sella risulta scaduta. Controlla la pagina Abbonamento per verificare la copertura e la gestione del rinnovo.',
            default => 'È stata rilevata una segnalazione operativa nel tuo workspace.',
        };

        return (new MailMessage)
            ->subject('Duplikat: segnalazione operativa')
            ->greeting('Controlla lo stato delle tue copie')
            ->line($description)
            ->line('Elementi rilevati durante la verifica: '.$alert->issue_count.'.')
            ->line('Controlla lo stato aggiornato nel pannello prima di intervenire. Questo avviso non reinvia operazioni.')
            ->action('Apri il centro notifiche', rtrim((string) config('app.url'), '/').'/?alerts=1');
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 60, 300];
    }
}
