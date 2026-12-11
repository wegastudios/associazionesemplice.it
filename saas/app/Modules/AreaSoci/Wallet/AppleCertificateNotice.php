<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Wallet;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Avviso allo staff: il certificato di Apple Wallet della piattaforma sta per scadere, è scaduto o non si legge.
 * Mai chiavi né percorsi completi nel testo.
 */
final class AppleCertificateNotice extends Notification
{
    public const EXPIRING = 'expiring';

    public const EXPIRED = 'expired';

    public const PROBLEM = 'problem';

    public function __construct(
        public readonly string $kind,
        public readonly ?int $days = null,
        public readonly ?string $expires = null,
        public readonly ?string $reason = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** Chi rinnova, dalla configurazione (config/wallet.php); senza nome lo dice. */
    private static function renewerLine(): string
    {
        $who = config('wallet.reminders.renewer');

        return is_string($who) && trim($who) !== '' ? 'Chi rinnova: '.trim($who).'.' : 'Nessuno è indicato come responsabile del rinnovo (WALLET_APPLE_RENEWER): assegnalo.';
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->greeting('Ciao,');
        if ($this->kind === self::PROBLEM) {
            return $mail->subject('Associazione Semplice · Il certificato di Apple Wallet non si legge')
                ->line('Il certificato di Apple Wallet è configurato ma il server non riesce a usarlo: '.($this->reason ?? 'motivo non indicato').'.')
                ->line('Finché non torna a posto, i soci non possono aggiungere la tessera ad Apple Wallet (le tessere già nei telefoni restano).')
                ->line('Controlla i file indicati in WALLET_APPLE_* nel file d\'ambiente del server e lancia «php artisan saas:wallet:check». Riceverai questo avviso una volta al giorno finché non è risolto.');
        }
        if ($this->kind === self::EXPIRED) {
            return $mail->subject('Associazione Semplice · Il certificato di Apple Wallet è scaduto')
                ->line("Il certificato di Apple Wallet è scaduto il {$this->expires}: i nuovi soci non possono più aggiungere la tessera ad Apple Wallet. Le tessere già nei telefoni restano e continuano a mostrare il codice.")
                ->line('Rinnova subito il certificato «Pass Type ID» dal tuo account Apple Developer, mettilo sul server al posto del vecchio e lancia «php artisan saas:wallet:check». Riceverai questo avviso una volta al giorno finché non è risolto.')
                ->line('La procedura è in docs/WALLET_APPLE.md.');
        }

        $left = (int) $this->days;

        return $mail->subject("Associazione Semplice · Il certificato di Apple Wallet scade tra {$left} ".($left === 1 ? 'giorno' : 'giorni'))
            ->line("Il certificato di Apple Wallet scade il {$this->expires} (tra {$left} ".($left === 1 ? 'giorno' : 'giorni').'). Dopo, i nuovi soci non potranno più aggiungere la tessera ad Apple Wallet; quelle già nei telefoni restano.')
            ->line(self::renewerLine())
            ->line('Rinnova il certificato «Pass Type ID» dal tuo account Apple Developer (Certificates, Identifiers & Profiles), mettilo sul server al posto del vecchio e lancia «php artisan saas:wallet:check» per controllare.')
            ->line('Gli avvisi arrivano a 60, 30, 14 e 7 giorni dalla scadenza. La procedura è in docs/WALLET_APPLE.md.');
    }
}
