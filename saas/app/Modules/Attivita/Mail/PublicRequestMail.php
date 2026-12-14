<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Mail;

use App\Modules\Core\Contracts\MailText;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Email delle richieste di posto dal sito (a chi chiede e alla segreteria): oggetto e testo del plugin, una riga per paragrafo.
 * Le righe arrivano già pronte: chi le scrive passa da MailText i testi scritti da altri (nomi, attività), non gli indirizzi
 * della segreteria. Alla segreteria un pulsante per la coda.
 */
final class PublicRequestMail extends Notification
{
    /** @param  list<string>  $lines */
    public function __construct(
        public readonly string $subject,
        public readonly string $greeting,
        public readonly array $lines,
        public readonly string $orgName,
        public readonly ?string $actionUrl = null,
        public readonly string $actionLabel = 'Apri le richieste dal sito',
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $org = MailText::plain($this->orgName);
        $mail = (new MailMessage)->subject(($org !== '' ? $org.' · ' : '').MailText::plain($this->subject))->greeting(MailText::plain($this->greeting));
        foreach ($this->lines as $l) {
            $mail->line($l);
        }
        if ($this->actionUrl !== null) {
            $mail->action($this->actionLabel, $this->actionUrl);
        }

        return $mail->salutation($org !== '' ? 'A presto, '.$org : 'A presto');
    }
}
