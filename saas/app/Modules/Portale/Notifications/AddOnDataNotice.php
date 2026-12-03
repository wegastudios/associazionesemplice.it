<?php

declare(strict_types=1);

namespace App\Modules\Portale\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Al titolare: i dati di un add-on tolto si cancellano tra poco (decisione del titolare del 2/12/2026). Per tenerli si
 * riattiva l'add-on dall'abbonamento: tutto riappare com'era. Nessun dato dei soci nel messaggio.
 */
final class AddOnDataNotice extends Notification
{
    /** Nomi per il titolare dei pacchetti, nel messaggio. */
    private const NAMES = [
        'member_area' => 'Area soci e pagamenti', 'resources' => 'Risorse e prenotazioni', 'site' => 'Sito',
        'einvoice' => 'Fattura elettronica', 'communications' => 'Comunicazioni', 'association_life' => 'Vita associativa',
        'sport' => 'Sport', 'treasury' => 'Tesoreria', 'fiscal' => 'Fiscale', 'advanced_accounting' => 'Contabilità avanzata',
        'ai_byok' => 'AI con la propria chiave',
        'member_app' => 'App dei soci',
        'einvoice_archive' => 'Archivio di legge',
    ];

    public function __construct(
        public readonly string $ownerName,
        public readonly string $orgName,
        public readonly string $package,
        public readonly string $purgeOn,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = self::NAMES[$this->package] ?? $this->package;

        return (new MailMessage)
            ->subject("Associazione Semplice · I dati di «{$name}» si cancellano il {$this->purgeOn}")
            ->greeting($this->ownerName !== '' ? "Ciao {$this->ownerName}," : 'Ciao,')
            ->line("{$this->orgName} non ha più l'add-on «{$name}». I suoi dati sono stati conservati per 12 mesi, senza essere visibili né esportabili.")
            ->line("Il {$this->purgeOn} si cancellano per sempre.")
            ->line('Se vuoi tenerli, riattiva l\'add-on dall\'abbonamento prima di quella data: tutto riappare com\'era e puoi scaricare la copia di sicurezza.')
            ->line('Se non ti servono, non devi fare niente.');
    }
}
