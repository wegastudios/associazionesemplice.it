<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Wallet;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Promemoria allo staff su Apple Wallet: rinnovo annuale dell'iscrizione ad Apple Developer, prova trimestrale di emissione. */
final class WalletReminderNotice extends Notification
{
    public const RENEWAL = 'renewal';

    public const OVERDUE = 'overdue';

    public const TEST = 'test';

    public function __construct(public readonly string $kind, public readonly ?int $days = null, public readonly ?string $date = null, public readonly ?string $renewer = null) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->greeting('Ciao,');
        $who = $this->renewer !== null && $this->renewer !== '' ? "Chi rinnova: {$this->renewer}." : 'Nessuno è indicato come responsabile del rinnovo (WALLET_APPLE_RENEWER): assegnalo.';

        if ($this->kind === self::TEST) {
            return $mail->subject('Associazione Semplice · Prova trimestrale della tessera nel telefono')
                ->line('Una volta a trimestre si controlla che la tessera nel telefono si crei davvero: con un socio di prova, scarica la tessera da un iPhone e controlla che si aggiunga ad Apple Wallet e mostri il codice.')
                ->line('Se non si aggiunge, controlla il certificato («php artisan saas:wallet:check») e le copie di sicurezza dei file. La procedura è in docs/WALLET_APPLE.md.');
        }
        if ($this->kind === self::OVERDUE) {
            return $mail->subject('Associazione Semplice · Iscrizione ad Apple Developer: data di rinnovo passata')
                ->line("La data di rinnovo dell'iscrizione ad Apple Developer Program ({$this->date}) è passata. Se hai rinnovato, aggiorna WALLET_APPLE_DEVELOPER_RENEWS_ON con la nuova scadenza; se no, rinnova subito: senza iscrizione il certificato non si può rinnovare.")
                ->line($who);
        }
        $left = (int) $this->days;

        return $mail->subject("Associazione Semplice · Rinnovo di Apple Developer tra {$left} ".($left === 1 ? 'giorno' : 'giorni'))
            ->line("L'iscrizione ad Apple Developer Program (account unico di Associazione Semplice) si rinnova il {$this->date}. Senza iscrizione attiva non si può rinnovare il certificato della tessera nel telefono.")
            ->line($who)
            ->line('Dopo il rinnovo aggiorna WALLET_APPLE_DEVELOPER_RENEWS_ON nel file d\'ambiente del server. Gli avvisi arrivano a 60, 30, 14 e 7 giorni.');
    }
}
