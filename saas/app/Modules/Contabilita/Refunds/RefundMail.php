<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Refunds;

use App\Modules\Core\Contracts\MailText;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Email al volontario (o al suo genitore o tutore) quando il rimborso è approvato, rifiutato o pagato. Oggetto e testo del
 * plugin (Refunds::notify); in fondo il nome dell'associazione e il pulsante dell'area soci, se l'associazione ce l'ha.
 */
final class RefundMail extends Notification
{
    public function __construct(
        public readonly string $subject,
        public readonly string $greeting,
        public readonly string $body,
        public readonly string $orgName,
        public readonly ?string $areaUrl,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $org = MailText::plain($this->orgName);
        $mail = (new MailMessage)->subject(($org !== '' ? $org.' · ' : '').$this->subject)->greeting($this->greeting)->line(MailText::plain($this->body));
        if ($this->areaUrl !== null) {
            $mail->action('Apri l\'area soci', $this->areaUrl);
        }

        return $mail->salutation($org !== '' ? 'A presto, '.$org : 'A presto');
    }
}
