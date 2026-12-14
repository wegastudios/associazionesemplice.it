<?php

declare(strict_types=1);

namespace App\Modules\Portale\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Al titolare: alcuni file dei documenti arrivano a fine conservazione e si cancellano (decisioni del titolare del
 * 9/12/2026). Si cancellano solo i file: movimenti, ricevute e verbali restano. Con il numero dei file, la data e la strada
 * per l'esportazione completa; se un anno non è chiuso, l'invito a chiuderlo. Nessun dato dei soci nel messaggio.
 */
final class DocumentExpiryNotice extends Notification
{
    public function __construct(
        public readonly string $ownerName,
        public readonly string $orgName,
        public readonly int $files,
        public readonly string $purgeOn,
        public readonly bool $unclosedYear,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $what = $this->files === 1 ? '1 file' : "{$this->files} file";
        $mail = (new MailMessage)
            ->subject("Associazione Semplice · {$what} dei documenti si cancellano il {$this->purgeOn}")
            ->greeting($this->ownerName !== '' ? "Ciao {$this->ownerName}," : 'Ciao,')
            ->line("Il {$this->purgeOn} si cancellano per sempre {$what} di {$this->orgName}: allegati e giustificativi arrivati a fine conservazione.")
            ->line('Si cancellano solo i file. Movimenti, ricevute, verbali e rendiconti restano nel gestionale.')
            ->line('Senza l\'Archivio documenti i file restano 12 mesi dopo la chiusura dell\'anno fiscale. La conservazione dei documenti per i termini di legge è a carico dell\'associazione.')
            ->line('Per tenerli scarica adesso una copia di sicurezza completa, che contiene tutti i file, da Gestionale → Copie di sicurezza.');
        if ($this->unclosedYear) {
            $mail->line('Tra questi ci sono file di un anno fiscale che non hai ancora chiuso nel gestionale: chiudilo dal Rendiconto. I file di un anno mai chiuso si cancellano comunque 24 mesi dopo la sua fine.');
        }

        return $mail->line('Se attivi l\'Archivio documenti prima di quella data, i file restano fino a 10 anni.')
            ->line('Se non ti servono, non devi fare niente.');
    }
}
