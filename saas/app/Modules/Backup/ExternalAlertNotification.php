<?php

declare(strict_types=1);

namespace App\Modules\Backup;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Avviso all'amministrazione: la copia esterna dei backup non parte (una volta per guasto) o è ripartita. */
final class ExternalAlertNotification extends Notification
{
    public function __construct(
        public readonly bool $down,
        public readonly string $since,
        public readonly ?string $reason = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        if ($this->down) {
            return (new MailMessage)
                ->subject('Associazione Semplice · Copia esterna dei backup non riuscita')
                ->greeting('Ciao,')
                ->line("dal {$this->since} l'invio dei dump alla copia esterna non riesce: ".($this->reason ?? 'motivo non indicato').'.')
                ->line('I dump continuano sul server e sulla copia oraria del PC: manca solo la copia esterna.')
                ->line('Controlla la destinazione da Gestisci SaaS → Impostazioni → Copia esterna (pulsante «Prova»).')
                ->line('Non arrivano altri avvisi per questo guasto: ne arriva uno quando l\'invio riparte.');
        }

        return (new MailMessage)
            ->subject('Associazione Semplice · Copia esterna dei backup ripartita')
            ->greeting('Ciao,')
            ->line("l'invio dei dump alla copia esterna funziona di nuovo (guasto iniziato il {$this->since}).");
    }
}
