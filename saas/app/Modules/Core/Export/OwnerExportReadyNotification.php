<?php

declare(strict_types=1);

namespace App\Modules\Core\Export;

use App\Modules\Core\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Al titolare: la copia completa preparata dalla piattaforma è pronta (Core\Contracts\OwnerExports). */
final class OwnerExportReadyNotification extends Notification
{
    public function __construct(public readonly string $orgName, public readonly string $until) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Associazione Semplice · Copia completa dei dati pronta')
            ->greeting("Ciao {$notifiable->name},")
            ->line("abbiamo preparato una copia completa dei dati di {$this->orgName}: soci, movimenti, ricevute, rendiconti, documenti e certificati medici.")
            ->line("Puoi scaricarla fino al {$this->until}: entra nel gestionale, apri «Copie di sicurezza» e conferma la tua password.")
            ->action('Apri le copie di sicurezza', rtrim(config()->string('app.url'), '/').'/gestionale/esportazione')
            ->line('Il file è un archivio ZIP che si apre con qualsiasi computer. Conservalo in un posto sicuro: contiene dati personali.');
    }
}
