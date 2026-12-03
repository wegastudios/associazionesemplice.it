<?php

declare(strict_types=1);

namespace App\Modules\Piattaforma\Admin;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Al titolare: lo staff ha sospeso o riattivato un sito dell'associazione (pagina «Moderazione siti»), con il motivo.
 * Nessun dato dei soci nel messaggio.
 */
final class SiteModerationNotice extends Notification
{
    public function __construct(
        public readonly bool $suspended,
        public readonly string $ownerName,
        public readonly string $orgName,
        public readonly string $url,
        public readonly string $reason,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->greeting($this->ownerName !== '' ? "Ciao {$this->ownerName}," : 'Ciao,');
        if ($this->suspended) {
            return $mail->subject('Associazione Semplice · Sito sospeso')
                ->line("abbiamo sospeso il sito di {$this->orgName} ({$this->url}): le pagine pubbliche mostrano «sito sospeso». Il gestionale e i dati non cambiano.")
                ->line("Motivo: {$this->reason}")
                ->line('Se hai tolto il contenuto o pensi che sia un errore, scrivi all\'assistenza di Associazione Semplice: controlliamo e, se va bene, riattiviamo il sito.');
        }

        return $mail->subject('Associazione Semplice · Sito di nuovo online')
            ->line("il sito di {$this->orgName} ({$this->url}) è di nuovo online.")
            ->line("Nota: {$this->reason}");
    }
}
